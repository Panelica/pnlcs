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

    public function create(Service $service): array
    {
        self::$createCalls++;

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
