<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\HestiaCP\HestiaCPModule;
use Tests\TestCase;

/**
 * HestiaCP on the usage provider: the same figures the legacy columns kept,
 * declared as metrics and read through one call per server.
 */
function hestiaProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'hestiacp',
        'hostname' => 'hestia-provider.test',
        'ip_address' => '',
        'port' => 8083,
        'username' => 'admin',
        'password' => 'admin-secret',
        'access_hash' => '',
    ]);
}

function hestiaProviderService(Server $server): Service
{
    $client = Client::factory()->create();
    $group = ProductGroup::factory()->create();
    $product = Product::factory()->create([
        'group_id' => $group->id,
        'server_type' => 'hestiacp',
        'config_options' => json_encode(['package_name' => 'default']),
    ]);

    $service = Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'server_id' => $server->id,
        'domain' => 'provider.test',
        'status' => 'active',
        'username' => 'shopuser',
    ]);

    $service->forceFill(['module_data' => ['hestia_username' => 'shopuser']])->save();

    return $service;
}

function hestiaProviderListing(array $overrides = []): string
{
    return json_encode(['shopuser' => array_merge([
        'PACKAGE' => 'default',
        'DISK_QUOTA' => '1024',
        'BANDWIDTH' => '10240',
        'U_DISK' => '512',
        'U_BANDWIDTH' => '2048',
    ], $overrides)]);
}

final class HestiaUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new HestiaCPModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('bytes', $module->metrics()[0]['unit']);
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bw_usage', $module->metrics()[1]['legacy_used']);
    }

    public function test_the_snapshot_reports_bytes_and_keeps_unlimited_as_no_limit(): void
    {
        Http::fake(['*' => Http::response(hestiaProviderListing(['DISK_QUOTA' => 'unlimited']), 200)]);

        $service = hestiaProviderService(hestiaProviderServer());
        $snapshot = (new HestiaCPModule)->snapshot($service->fresh(['server']));

        self::assertSame(512 * 1048576, $snapshot['disk']['used']);
        self::assertNull($snapshot['disk']['limit']);
        self::assertSame(2048 * 1048576, $snapshot['bandwidth']['used']);
        self::assertSame(10240 * 1048576, $snapshot['bandwidth']['limit']);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns(): void
    {
        Http::fake(['*' => Http::response(hestiaProviderListing(), 200)]);

        $service = hestiaProviderService(hestiaProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(512, $fresh->disk_usage);
        self::assertSame(1024, $fresh->disk_limit);
        self::assertSame(2048, $fresh->bw_usage);
        self::assertSame(10240, $fresh->bw_limit);

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'used' => 512 * 1048576,
            'limit' => 1024 * 1048576,
            'unit' => 'bytes',
        ]);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'bandwidth',
            'used' => 2048 * 1048576,
            'limit' => 10240 * 1048576,
        ]);
    }

    public function test_an_account_hestia_does_not_list_is_an_error_not_a_metric(): void
    {
        Http::fake(['*' => Http::response(json_encode(['someoneelse' => ['U_DISK' => '1']]), 200)]);

        $service = hestiaProviderService(hestiaProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
