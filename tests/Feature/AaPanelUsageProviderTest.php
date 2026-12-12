<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Servers\AaPanel\AaPanelModule;
use Tests\TestCase;

/**
 * aaPanel on the usage provider: the same bulk account list, declared as
 * metrics and polled through the provider.
 */
function aaUsageServer(): Server
{
    return Server::factory()->create([
        'type' => 'aapanel', 'hostname' => 'aa-provider.test', 'ip_address' => '',
        'port' => 39361, 'username' => '', 'password' => '', 'access_hash' => 'aa-usage-key',
        'active' => true,
    ]);
}

function aaUsageService(Server $server, array $moduleData = []): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create(['email' => 'owner@example.com'])->id,
        'product_id' => Product::factory()->create([
            'group_id' => ProductGroup::factory()->create()->id,
            'server_type' => 'aapanel',
            'config_options' => json_encode(['package_name' => 'Starter']),
        ])->id,
        'server_id' => $server->id,
        'domain' => 'aa-provider.test',
        'status' => 'active',
        'username' => 'shopuser',
        'password' => 'Secret-pass-1',
    ]);

    $service->forceFill(['module_data' => $moduleData ?: [
        'aapanel_account_id' => 12,
        'aapanel_username' => 'shopuser',
        'aapanel_owner' => 'pnlcs:owner',
        'aapanel_server_id' => $server->id,
    ]])->save();

    return $service->fresh();
}

function aaUsageAccount(array $overrides = []): array
{
    return array_merge([
        'account_id' => 12, 'username' => 'shopuser', 'remark' => 'pnlcs:owner',
        'disk_space_quota' => 1073741824, 'disk_space_used' => 52428800,
        'monthly_bandwidth_limit' => 10737418240, 'monthly_bandwidth_used' => 1048576,
    ], $overrides);
}

function fakeAaUsageApi(array $accounts = []): void
{
    $rows = $accounts ?: [aaUsageAccount()];

    Http::fake(function (Request $request) use ($rows) {
        $action = basename(parse_url($request->url(), PHP_URL_PATH), '.json');

        return Http::response(match ($action) {
            'get_service_info' => ['status' => 0, 'message' => ['install_status' => 2, 'run_status' => 1, 'version' => '3.0.4', 'server_port' => '41735']],
            'get_package_list' => ['status' => 0, 'message' => ['list' => [], 'page' => ['count' => 0]]],
            'get_account_list' => ['status' => 0, 'msg' => 'ok', 'message' => ['list' => $rows, 'page' => ['count' => count($rows)]]],
            default => ['status' => -1, 'msg' => 'unknown'],
        });
    });
}

final class AaPanelUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new AaPanelModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bw_limit', $module->metrics()[1]['legacy_limit']);
    }

    public function test_the_snapshot_reports_the_account_usage_in_bytes(): void
    {
        fakeAaUsageApi();

        $service = aaUsageService(aaUsageServer());

        $snapshot = (new AaPanelModule)->snapshot($service->fresh(['server']));

        self::assertSame(50 * 1048576, $snapshot['disk']['used']);
        self::assertSame(1024 * 1048576, $snapshot['disk']['limit']);
        self::assertSame(1 * 1048576, $snapshot['bandwidth']['used']);
        self::assertSame(10240 * 1048576, $snapshot['bandwidth']['limit']);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns(): void
    {
        fakeAaUsageApi();

        $service = aaUsageService(aaUsageServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(50, $fresh->disk_usage);
        self::assertSame(1024, $fresh->disk_limit);
        self::assertSame(1, $fresh->bw_usage);
        self::assertSame(10240, $fresh->bw_limit);

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'used' => 50 * 1048576,
            'limit' => 1024 * 1048576,
        ]);
    }

    public function test_an_account_the_panel_does_not_list_is_an_error_not_a_metric(): void
    {
        fakeAaUsageApi([aaUsageAccount(['account_id' => 99, 'username' => 'other'])]);

        $service = aaUsageService(aaUsageServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
