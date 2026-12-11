<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Modules\Servers\DirectAdmin\DirectAdminModule;
use Tests\TestCase;

/**
 * DirectAdmin on the usage provider: the same two commands, declared as
 * metrics and polled through the provider.
 */
function daProviderServer(): Server
{
    return Server::factory()->create([
        'type' => 'directadmin',
        'hostname' => 'da-provider.test',
        'ip_address' => '',
        'port' => 2222,
        'username' => 'admin',
        'password' => 'admin-secret',
        'access_hash' => '',
        'active' => true,
    ]);
}

function daProviderService(Server $server, string $username = 'shopuser'): Service
{
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id,
        'status' => 'active',
        'domain' => 'da-provider.test',
        'username' => $username,
    ]);

    $service->forceFill(['module_data' => ['da_username' => $username]])->save();

    return $service;
}

function fakeDaProviderApi(string $usage = 'quota=512&bandwidth=2048', string $config = 'quota=1024&bandwidth=10240'): void
{
    Http::fake([
        '*CMD_API_SHOW_USER_USAGE*' => Http::response($usage, 200),
        '*CMD_API_SHOW_USER_CONFIG*' => Http::response($config, 200),
    ]);
}

final class DirectAdminUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new DirectAdminModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('disk_limit', $module->metrics()[0]['legacy_limit']);
        self::assertSame('bw_usage', $module->metrics()[1]['legacy_used']);
        self::assertSame('bw_limit', $module->metrics()[1]['legacy_limit']);
    }

    public function test_the_snapshot_reports_megabytes_as_bytes(): void
    {
        fakeDaProviderApi();

        $service = daProviderService(daProviderServer());

        $snapshot = (new DirectAdminModule)->snapshot($service->fresh(['server']));

        self::assertSame(512 * 1048576, $snapshot['disk']['used']);
        self::assertSame(1024 * 1048576, $snapshot['disk']['limit']);
        self::assertSame(2048 * 1048576, $snapshot['bandwidth']['used']);
        self::assertSame(10240 * 1048576, $snapshot['bandwidth']['limit']);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns(): void
    {
        fakeDaProviderApi();

        $service = daProviderService(daProviderServer());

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

        // One usage command and one config command for the account.
        Http::assertSentCount(2);
    }

    public function test_an_unlimited_allowance_keeps_the_stored_limit(): void
    {
        fakeDaProviderApi('quota=512&bandwidth=2048', 'quota=unlimited&bandwidth=unlimited');

        $service = daProviderService(daProviderServer());
        $service->update(['disk_limit' => 5000, 'bw_limit' => 7000]);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();

        self::assertSame(512, $fresh->disk_usage);
        self::assertSame(2048, $fresh->bw_usage);
        self::assertSame(5000, $fresh->disk_limit);
        self::assertSame(7000, $fresh->bw_limit);
    }

    public function test_an_account_directadmin_will_not_answer_for_is_an_error_not_a_metric(): void
    {
        fakeDaProviderApi('error=1&text=Unable to show user');

        $service = daProviderService(daProviderServer());

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        self::assertSame(0, $service->fresh()->disk_usage);
        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
