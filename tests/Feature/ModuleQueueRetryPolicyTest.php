<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ServerModuleInterface;
use App\Models\Client;
use App\Models\ModuleQueue;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use Tests\TestCase;

final class QueueTestModule implements ServerModuleInterface
{
    /** @var array<string, mixed> */
    public static array $createResult = ['success' => true, 'message' => 'ok'];

    public static int $createCalls = 0;

    /** When set, create() throws this instead of returning a result. */
    public static ?string $createThrows = null;

    public function create(Service $service): array
    {
        self::$createCalls++;

        if (self::$createThrows !== null) {
            throw new \RuntimeException(self::$createThrows);
        }

        return self::$createResult;
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function usageUpdate(Server $server): array
    {
        return ['updated' => 0, 'errors' => 0];
    }

    public function testConnection(Server $server): bool
    {
        return true;
    }

    public function getConfigFields(): array
    {
        return [];
    }

    public function getModuleName(): string
    {
        return 'acmequeue';
    }
}

final class ModuleQueueRetryPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        QueueTestModule::$createCalls = 0;
        QueueTestModule::$createResult = ['success' => true, 'message' => 'ok'];
        QueueTestModule::$createThrows = null;

        app(ModuleRegistry::class)->registerServer('acmequeue', QueueTestModule::class);
    }

    public function test_it_honours_the_module_retry_after(): void
    {
        QueueTestModule::$createResult = [
            'success' => false,
            'message' => 'busy',
            'retryable' => true,
            'retry_after' => 120,
        ];
        [$queue, $service] = $this->queue();

        $before = now();
        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('pending', $queue->status);
        self::assertSame(1, $queue->attempts);
        self::assertNull($queue->locked_until);
        self::assertNull($queue->locked_by);
        self::assertNotNull($queue->next_attempt_at);
        self::assertTrue($queue->next_attempt_at->between($before->copy()->addSeconds(110), $before->copy()->addSeconds(130)));
    }

    public function test_a_permanent_refusal_stops_the_queue(): void
    {
        QueueTestModule::$createResult = [
            'success' => false,
            'message' => 'not allowed',
            'retryable' => false,
            'error_code' => 'AUTH',
        ];
        [$queue] = $this->queue();

        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('failed', $queue->status);
        self::assertNull($queue->next_attempt_at);
        self::assertSame('AUTH', $queue->error_code);
        self::assertNull($queue->locked_until);
    }

    public function test_a_row_leased_by_another_worker_is_left_alone(): void
    {
        [$queue] = $this->queue();
        $queue->update([
            'locked_until' => now()->addMinutes(10),
            'locked_by' => 'other-worker:1',
        ]);

        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('pending', $queue->status);
        self::assertSame(0, QueueTestModule::$createCalls);
        self::assertSame('other-worker:1', $queue->locked_by);
    }

    public function test_a_successful_action_completes_the_row_and_the_service(): void
    {
        [$queue, $service] = $this->queue();

        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('completed', $queue->status);
        self::assertNull($queue->locked_until);
        self::assertSame('active', $service->refresh()->status);
    }


    /*
     * The three below are about what a module is allowed to hand the core.
     * A module is third-party code; error_code goes into a 64-character
     * column and retry_after onto a timestamp the scheduler reads.
     */

    public function test_an_overlong_error_code_is_cut_to_what_the_column_holds(): void
    {
        QueueTestModule::$createResult = [
            'success' => false,
            'message' => 'refused',
            'retryable' => false,
            'error_code' => str_repeat('E', 200),
        ];
        [$queue] = $this->queue();

        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('failed', $queue->status);
        self::assertSame(64, mb_strlen((string) $queue->error_code));
    }

    public function test_a_negative_retry_after_keeps_the_historical_backoff(): void
    {
        QueueTestModule::$createResult = [
            'success' => false,
            'message' => 'busy',
            'retryable' => true,
            'retry_after' => -3600,
        ];
        [$queue] = $this->queue();

        $before = now();
        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('pending', $queue->status);
        self::assertNotNull($queue->next_attempt_at);
        self::assertTrue($queue->next_attempt_at->greaterThan($before), 'the retry must not be scheduled in the past');
        self::assertTrue($queue->next_attempt_at->between($before->copy()->addMinutes(4), $before->copy()->addMinutes(6)));
    }

    public function test_a_retry_after_longer_than_a_day_is_capped(): void
    {
        QueueTestModule::$createResult = [
            'success' => false,
            'message' => 'busy',
            'retryable' => true,
            'retry_after' => 1000000000,
        ];
        [$queue] = $this->queue();

        $before = now();
        $this->artisan('pnlcs:module-queue', ['--id' => $queue->id])->assertSuccessful();

        $queue->refresh();
        self::assertSame('pending', $queue->status);
        self::assertNotNull($queue->next_attempt_at);
        self::assertTrue($queue->next_attempt_at->between($before->copy()->addSeconds(86300), $before->copy()->addSeconds(86500)));
    }

    /*
     * A module that throws is still read for whether the message can ever come
     * right: "no such account" on the first attempt reads the same on the
     * fifth, and retrying it delays the alert that somebody has to look.
     */
    public function test_an_exception_that_can_never_succeed_is_not_retried(): void
    {
        QueueTestModule::$createThrows = 'No such account on the panel';
        [$queue, $service] = $this->queue();
        $queue->delete();

        app(\App\Services\ProvisioningService::class)->createAccount($service->refresh());

        $entry = ModuleQueue::where('service_id', $service->id)->where('action', 'create')->sole();
        self::assertSame('failed', $entry->status);
        self::assertNull($entry->next_attempt_at);
    }

    /**
     * @return array{0: ModuleQueue, 1: Service}
     */
    private function queue(): array
    {
        $server = Server::factory()->create(['type' => 'acmequeue']);
        $product = Product::factory()->create([
            'group_id' => ProductGroup::factory()->create()->id,
            'server_type' => 'acmequeue',
        ]);
        $service = Service::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'domain' => 'queue.example.test',
            'status' => 'pending',
        ]);

        $queue = ModuleQueue::create([
            'service_id' => $service->id,
            'action' => 'create',
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 3,
            'next_attempt_at' => now(),
        ]);

        return [$queue, $service];
    }
}
