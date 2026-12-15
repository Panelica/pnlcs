<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\CPanel\CPanelModule;
use Tests\TestCase;

/**
 * cPanel on the usage provider: the same two bulk calls, the same figures, now
 * declared as metrics and read through the poller.
 */
function cpanelProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'cpanel',
        'hostname' => 'whm-provider.example.test',
        'ip_address' => null,
        'port' => 2087,
        'username' => 'root',
        'access_hash' => 'TOKEN',
        'active' => true,
    ]);
}

function cpanelProviderService(Server $server, string $username): Service
{
    return Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id,
        'status' => 'active',
        'domain' => $username.'.example',
        'username' => $username,
    ]);
}

function fakeCpanelProviderApi(): void
{
    Http::fake([
        '*listaccts*' => Http::response([
            'metadata' => ['result' => 1],
            'data' => ['acct' => [
                ['user' => 'shopuser', 'diskused' => '512M', 'disklimit' => '1024M'],
            ]],
        ], 200),
        '*showbw*' => Http::response([
            'metadata' => ['result' => 1],
            'data' => ['acct' => [
                ['user' => 'shopuser', 'totalbytes' => 2147483648, 'limit' => '10737418240'],
            ]],
        ], 200),
    ]);
}

final class CpanelUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new CPanelModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bw_usage', $module->metrics()[1]['legacy_used']);
    }

    public function test_the_snapshot_reports_bytes_from_the_bulk_calls(): void
    {
        fakeCpanelProviderApi();

        $service = cpanelProviderService(cpanelProviderServer(), 'shopuser');

        $snapshot = (new CPanelModule)->snapshot($service->fresh(['server']));

        self::assertSame(512 * 1048576, $snapshot['disk']['used']);
        self::assertSame(1024 * 1048576, $snapshot['disk']['limit']);
        self::assertSame(2048 * 1048576, $snapshot['bandwidth']['used']);
        self::assertSame(10240 * 1048576, $snapshot['bandwidth']['limit']);
    }

    public function test_a_second_request_within_the_minute_does_not_list_the_server_again(): void
    {
        fakeCpanelProviderApi();
        $service = cpanelProviderService(cpanelProviderServer(), 'shopuser');

        // Each request builds its own module; the reading is shared.
        $first = (new CPanelModule)->snapshot($service->fresh(['server']));
        $second = (new CPanelModule)->snapshot($service->fresh(['server']));

        self::assertSame($first, $second);
        self::assertSame(512 * 1048576, $second['disk']['used']);
        Http::assertSentCount(2);

        $this->travel(CPanelModule::USAGE_CACHE_SECONDS + 1)->seconds();
        (new CPanelModule)->snapshot($service->fresh(['server']));
        Http::assertSentCount(4);
    }

    public function test_a_failed_reading_is_not_kept(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $service = cpanelProviderService(cpanelProviderServer(), 'shopuser');

        self::assertSame([], (new CPanelModule)->snapshot($service->fresh(['server'])));
        (new CPanelModule)->snapshot($service->fresh(['server']));

        Http::assertSentCount(4);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns_with_two_calls(): void
    {
        fakeCpanelProviderApi();

        $server = cpanelProviderServer();
        $service = cpanelProviderService($server, 'shopuser');
        cpanelProviderService($server, 'otheruser');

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
        ]);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'bandwidth',
            'used' => 2048 * 1048576,
            'limit' => 10240 * 1048576,
        ]);

        // The provider reads both bulk endpoints once for the whole server.
        Http::assertSentCount(2);
    }

    public function test_an_unlimited_allowance_keeps_the_stored_limit(): void
    {
        Http::fake([
            '*listaccts*' => Http::response([
                'metadata' => ['result' => 1],
                'data' => ['acct' => [
                    ['user' => 'shopuser', 'diskused' => '512M', 'disklimit' => 'unlimited'],
                ]],
            ], 200),
            '*showbw*' => Http::response([
                'metadata' => ['result' => 1],
                'data' => ['acct' => [
                    ['user' => 'shopuser', 'totalbytes' => 1048576, 'limit' => 0],
                ]],
            ], 200),
        ]);

        $service = cpanelProviderService(cpanelProviderServer(), 'shopuser');
        $service->update(['disk_limit' => 5000, 'bw_limit' => 7000]);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(512, $fresh->disk_usage);
        self::assertSame(1, $fresh->bw_usage);
        self::assertSame(5000, $fresh->disk_limit);
        self::assertSame(7000, $fresh->bw_limit);
    }

    public function test_an_account_that_is_not_on_the_server_is_an_error_not_a_metric(): void
    {
        Http::fake([
            '*listaccts*' => Http::response(['metadata' => ['result' => 1], 'data' => ['acct' => []]], 200),
            '*showbw*' => Http::response(['metadata' => ['result' => 1], 'data' => ['acct' => []]], 200),
        ]);

        $service = cpanelProviderService(cpanelProviderServer(), 'shopuser');

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
