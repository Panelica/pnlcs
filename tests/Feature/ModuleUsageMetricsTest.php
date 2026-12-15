<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleUsageInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Client;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Module\ModuleRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class UsageMetricsTestModule implements ModuleUsageInterface, ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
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
        return 'usagetest';
    }

    public function usageMetrics(): array
    {
        return [
            ['key' => 'disk', 'label' => 'Disk', 'unit' => 'bytes', 'icon' => 'fa-hard-drive', 'icon_client' => 'ri-hard-drive-2-line', 'legacy_used' => 'disk_usage', 'legacy_limit' => 'disk_limit'],
            ['key' => 'mailboxes', 'label' => 'Mailboxes', 'unit' => 'count'],
            ['key' => 'messages', 'label' => 'Messages', 'unit' => 'count'],
            ['key' => 'cpu', 'label' => 'CPU', 'unit' => 'percent'],
        ];
    }

    public function usageSnapshot(Service $service): array
    {
        return [
            'disk' => ['used' => 10 * 1048576, 'limit' => 100 * 1048576],
            'mailboxes' => ['used' => 3, 'limit' => 10],
            'messages' => ['used' => 42, 'limit' => null],
            'cpu' => ['used' => 99.6, 'limit' => '100'],
        ];
    }
}

final class ModuleUsageMetricsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerServer('usagetest', UsageMetricsTestModule::class);
    }

    public function test_polling_stores_metrics_and_keeps_legacy_columns(): void
    {
        $service = $this->service();

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $service->refresh();
        self::assertSame(10, $service->disk_usage);
        self::assertSame(100, $service->disk_limit);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'used' => 10 * 1048576,
            'limit' => 100 * 1048576,
            'icon_client' => 'ri-hard-drive-2-line',
        ]);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'mailboxes',
            'used' => 3,
            'limit' => 10,
        ]);
    }

    public function test_a_fraction_is_rounded_to_the_nearest_whole_number_not_cut_off(): void
    {
        $service = $this->service();

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'cpu',
            'used' => 100,
            'limit' => 100,
        ]);
    }

    public function test_the_live_endpoint_returns_the_declared_metrics(): void
    {
        $service = $this->service();
        $user = User::factory()->create();
        $user->clients()->attach($service->client_id);

        $this->actingAs($user)
            ->getJson(route('client.services.usage', $service))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('metrics.0.key', 'disk')
            ->assertJsonPath('metrics.0.used', 10 * 1048576)
            ->assertJsonPath('metrics.0.icon_client', 'ri-hard-drive-2-line')
            ->assertJsonPath('metrics.1.used', 3);
    }

    private function service(): Service
    {
        $server = Server::create([
            'name' => 'Usage test',
            'hostname' => 'usage.test',
            'type' => 'usagetest',
            'username' => 'client-id',
            'password' => 'secret',
            'access_hash' => null,
            'port' => 443,
            'active' => true,
            'settings' => [],
        ]);

        return Service::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'server_id' => $server->id,
            'status' => 'active',
            'module_data' => [],
        ]);
    }
}
