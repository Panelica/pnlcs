<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Vultr\VultrModule;
use Tests\TestCase;

/**
 * Vultr on the usage provider: the plan's disk as a limit, and the instance
 * facts the VPS panel reads, refreshed from the same bulk list.
 */
function vultrProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'vultr', 'hostname' => 'api.vultr-provider.test', 'ip_address' => '',
        'port' => 443, 'username' => '', 'password' => '', 'access_hash' => 'vultr-provider-key',
        'active' => true,
    ]);
}

function vultrProviderService(Server $server, string $instanceId = 'inst-1'): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id,
        'domain' => 'vps-provider.test',
        'status' => 'active',
    ]);

    $service->forceFill(['module_data' => ['vultr_instance_id' => $instanceId]])->save();

    return $service->fresh();
}

function fakeVultrProviderApi(array $instances = []): void
{
    $instances = $instances ?: [[
        'id' => 'inst-1', 'main_ip' => '203.0.113.10', 'ram' => 1024, 'disk' => 25, 'vcpu_count' => 1,
    ]];

    Http::fake(['*' => Http::response(['instances' => $instances], 200)]);
}

final class VultrUsageProviderTest extends TestCase
{
    public function test_it_declares_the_plan_disk_as_a_limit(): void
    {
        $module = new VultrModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk'], array_column($module->metrics(), 'key'));
        self::assertSame('bytes', $module->metrics()[0]['unit']);
        self::assertSame('disk_limit', $module->metrics()[0]['legacy_limit']);
    }

    public function test_the_snapshot_reports_the_limit_in_bytes_and_refreshes_the_instance_facts(): void
    {
        fakeVultrProviderApi();

        $server = vultrProviderServer();
        $service = vultrProviderService($server);

        $snapshot = (new VultrModule)->snapshot($service->fresh(['server']));

        self::assertNull($snapshot['disk']['used']);
        self::assertSame(25 * 1024 * 1048576, $snapshot['disk']['limit']);

        $data = $service->fresh()->module_data;
        self::assertSame(1024, $data['vultr_ram']);
        self::assertSame('203.0.113.10', $data['vultr_main_ip']);
    }

    public function test_polling_writes_the_limit_metric_and_keeps_the_legacy_column(): void
    {
        fakeVultrProviderApi();

        $service = vultrProviderService(vultrProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(25 * 1024, $service->fresh()->disk_limit);

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'limit' => 25 * 1024 * 1048576,
        ]);
    }

    public function test_an_instance_vultr_does_not_list_is_an_error_not_a_metric(): void
    {
        fakeVultrProviderApi([['id' => 'inst-9', 'disk' => 25]]);

        $service = vultrProviderService(vultrProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, (int) $service->fresh()->disk_limit);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
