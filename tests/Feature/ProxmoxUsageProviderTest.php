<?php

declare(strict_types=1);

namespace Tests\Feature;

use Modules\Servers\Proxmox\ProxmoxModule;
use Tests\Support\FakeProxmox;
use Tests\TestCase;

require_once __DIR__.'/../Support/proxmox_helpers.php';

/**
 * Proxmox on the usage provider: the cluster resource list read once, the
 * monthly traffic per guest, and the same legacy columns.
 */
final class ProxmoxUsageProviderTest extends TestCase
{
    public function test_it_declares_disk_and_bandwidth_through_the_manifest(): void
    {
        $module = new ProxmoxModule;

        self::assertNotNull($module->manifest()->usage);
        self::assertSame(['disk', 'bandwidth'], array_column($module->metrics(), 'key'));
        self::assertSame('disk_usage', $module->metrics()[0]['legacy_used']);
        self::assertSame('bw_limit', $module->metrics()[1]['legacy_limit']);
    }

    public function test_the_snapshot_reports_the_guest_disk_and_monthly_traffic(): void
    {
        $pve = FakeProxmox::install()->template(9000);
        $server = pveServer(['pool' => 'pnlcs']);
        $service = pveService($server);
        pveOwnedGuest($pve, $service, 150);

        $snapshot = (new ProxmoxModule)->snapshot($service->fresh(['server', 'product']));

        // The fake's guest has a 20 GB disk and no used disk figure.
        self::assertSame(20 * 1024 * 1048576, $snapshot['disk']['limit']);
        self::assertArrayNotHasKey('used', $snapshot['disk']);
        self::assertArrayHasKey('bandwidth', $snapshot);
        self::assertGreaterThan(0, $snapshot['bandwidth']['used']);
    }

    public function test_polling_writes_the_metrics_and_keeps_the_legacy_columns(): void
    {
        $pve = FakeProxmox::install()->template(9000);
        $server = pveServer(['pool' => 'pnlcs']);
        $service = pveService($server);
        pveOwnedGuest($pve, $service, 151);

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $fresh = $service->fresh();
        self::assertSame(20 * 1024, $fresh->disk_limit);
        self::assertGreaterThan(0, $fresh->bw_usage);

        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'disk',
            'limit' => 20 * 1024 * 1048576,
        ]);
        $this->assertDatabaseHas('service_usage_metrics', [
            'service_id' => $service->id,
            'metric_key' => 'bandwidth',
        ]);
    }

    public function test_a_guest_the_cluster_does_not_list_is_an_error_not_a_metric(): void
    {
        FakeProxmox::install()->template(9000);
        $server = pveServer(['pool' => 'pnlcs']);
        $service = pveService($server, [], ['proxmox_vmid' => 999, 'proxmox_node' => 'pve', 'proxmox_type' => 'qemu'], ['status' => 'active']);
        $service->forceFill(['module_data' => ['proxmox_vmid' => 999]])->save();

        $this->artisan('pnlcs:usage-polling')->assertSuccessful();

        $this->assertDatabaseMissing('service_usage_metrics', ['service_id' => $service->id]);
    }
}
