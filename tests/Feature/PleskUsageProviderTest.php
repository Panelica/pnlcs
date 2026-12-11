<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Plesk\PleskModule;
use Tests\TestCase;

/**
 * Plesk on the usage provider: the same statistics endpoint, declared as
 * metrics and polled through the provider.
 */
function pleskProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'plesk',
        'hostname' => 'plesk-provider.test',
        'ip_address' => '',
        'port' => 8443,
        'username' => 'admin',
        'access_hash' => 'PLESK-KEY',
        'active' => true,
    ]);
}

function pleskProviderService(Server $server, ?string $clientId = '42'): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id,
        'status' => 'active',
        'domain' => 'plesk-provider.test',
        'username' => 'pleskuser',
    ]);

    $service->forceFill(['module_data' => $clientId === null ? [] : ['plesk_client_id' => $clientId]])->save();

    return $service;
}

final class PleskUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new PleskModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bw_usage', $module->metrics()[1]['legacy_used']);
    }

    public function test_the_snapshot_reports_the_statistics_in_bytes(): void
    {
        Http::fake(['*clients/42/statistics*' => Http::response([
            'disk_space' => 1048576,
            'traffic' => 2097152,
        ], 200)]);

        $service = pleskProviderService(pleskProviderServer());

        $snapshot = (new PleskModule)->snapshot($service->fresh(['server']));

        self::assertSame(1048576, $snapshot['disk']['used']);
        self::assertSame(2097152, $snapshot['bandwidth']['used']);
    }

    public function test_polling_writes_the_metrics_and_the_legacy_columns(): void
    {
        Http::fake(['*clients/42/statistics*' => Http::response([
            'disk_space' => 1048576,
            'traffic' => 2097152,
        ], 200)]);

        $service = pleskProviderService(pleskProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(1, $fresh->disk_usage);
        self::assertSame(2, $fresh->bw_usage);

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'used' => 1048576,
        ]);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'bandwidth',
            'used' => 2097152,
        ]);
    }

    public function test_a_service_without_a_client_id_is_an_error_not_a_metric(): void
    {
        Http::fake();

        $service = pleskProviderService(pleskProviderServer(), null);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
