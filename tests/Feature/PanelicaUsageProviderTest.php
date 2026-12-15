<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Panelica\PanelicaModule;
use Tests\TestCase;

/**
 * Panelica on the usage provider: disk, bandwidth, the account counters and
 * the live CPU/RAM the dashboard used to read from liveUsage().
 */
function panelicaProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'panelica',
        'hostname' => 'panelica-provider.test',
        'ip_address' => '',
        'port' => 8443,
        'username' => '',
        'access_hash' => 'pk_live_test',
        'active' => true,
    ]);
}

function panelicaProviderService(Server $server, ?string $userId = '7'): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id,
        'status' => 'active',
        'domain' => 'panelica-provider.test',
        'username' => 'panelicauser',
    ]);

    $service->forceFill(['module_data' => $userId === null ? [] : ['panelica_user_id' => $userId]])->save();

    return $service;
}

function fakePanelicaProviderApi(bool $resources = true): void
{
    Http::fake([
        '*accounts/7/disk-usage*' => Http::response(['data' => ['used_mb' => 512, 'quota_mb' => 1024]], 200),
        '*accounts/7/stats*' => Http::response(['data' => [
            'bandwidth_mb' => 2048,
            'domain_count' => 3,
            'email_count' => 10,
            'ftp_count' => 2,
            'database_count' => 4,
        ]], 200),
        '*accounts/7/resource-usage*' => $resources
            ? Http::response(['data' => [
                'available' => true,
                'cpu_usage_percent' => 12.5,
                'memory_usage_mb' => 256,
                'memory_limit_mb' => 512,
            ]], 200)
            : Http::response(['data' => ['available' => false]], 404),
    ]);
}

final class PanelicaUsageProviderTest extends TestCase
{
    public function test_it_declares_capacity_counters_and_resources(): void
    {
        $module = new PanelicaModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(
            ['disk', 'bandwidth', 'domains', 'emails', 'ftp', 'databases', 'cpu', 'ram'],
            array_column($module->metrics(), 'key')
        );
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bytes', $module->metrics()[7]['unit']);
        self::assertSame('percent', $module->metrics()[6]['unit']);
    }

    public function test_the_snapshot_maps_every_endpoint(): void
    {
        fakePanelicaProviderApi();

        $service = panelicaProviderService(panelicaProviderServer());

        $snapshot = (new PanelicaModule)->snapshot($service->fresh(['server']));

        self::assertSame(512 * 1048576, $snapshot['disk']['used']);
        self::assertSame(1024 * 1048576, $snapshot['disk']['limit']);
        self::assertSame(2048 * 1048576, $snapshot['bandwidth']['used']);
        self::assertSame(3, $snapshot['domains']['used']);
        self::assertSame(10, $snapshot['emails']['used']);
        self::assertSame(2, $snapshot['ftp']['used']);
        self::assertSame(4, $snapshot['databases']['used']);
        self::assertSame(12.5, $snapshot['cpu']['used']);
        self::assertSame(100, $snapshot['cpu']['limit']);
        self::assertSame(256 * 1048576, $snapshot['ram']['used']);
        self::assertSame(512 * 1048576, $snapshot['ram']['limit']);
    }

    public function test_a_panel_without_the_resource_endpoint_still_reports_the_rest(): void
    {
        fakePanelicaProviderApi(resources: false);

        $service = panelicaProviderService(panelicaProviderServer());

        $snapshot = (new PanelicaModule)->snapshot($service->fresh(['server']));

        self::assertArrayHasKey('disk', $snapshot);
        self::assertArrayHasKey('domains', $snapshot);
        self::assertArrayNotHasKey('cpu', $snapshot);
        self::assertArrayNotHasKey('ram', $snapshot);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns(): void
    {
        fakePanelicaProviderApi();

        $service = panelicaProviderService(panelicaProviderServer());
        // Panelica reports no bandwidth allowance, so the stored limit is not
        // touched by the poll.
        $service->update(['bw_limit' => 5000]);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(512, $fresh->disk_usage);
        self::assertSame(1024, $fresh->disk_limit);
        self::assertSame(2048, $fresh->bw_usage);
        self::assertSame(5000, $fresh->bw_limit);

        foreach (['disk', 'bandwidth', 'domains', 'emails', 'ftp', 'databases', 'cpu', 'ram'] as $key) {
            $this->assertDatabaseHas('service_usage_metrics', [
                'service_id' => $service->id,
                'metric_key' => $key,
            ]);
        }

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'ram',
            'used' => 256 * 1048576,
            'limit' => 512 * 1048576,
        ]);
    }

    public function test_a_service_without_a_panelica_user_is_an_error_not_a_metric(): void
    {
        Http::fake();

        $service = panelicaProviderService(panelicaProviderServer(), null);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }

    /*
     * The tiles the page draws come from these labels, and a label that is not
     * a translation key is shown as it is written - in every language. The
     * strip was translated before the module declared its metrics, so the
     * labels have to stay keys that exist.
     */
    public function test_every_metric_is_named_with_a_translation_key_that_exists(): void
    {
        foreach ((new PanelicaModule)->metrics() as $metric) {
            self::assertTrue(
                \Illuminate\Support\Facades\Lang::has($metric['label'], 'en'),
                "label {$metric['label']} has no English translation",
            );
            self::assertTrue(
                \Illuminate\Support\Facades\Lang::has($metric['label'], 'tr'),
                "label {$metric['label']} has no Turkish translation",
            );
        }
    }
}
