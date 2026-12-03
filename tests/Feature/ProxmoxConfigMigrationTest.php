<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleValidationInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Server;
use Modules\Servers\Proxmox\ProxmoxModule;
use Tests\TestCase;

/**
 * The first built-in module migrated to the platform: its server settings used
 * to live in a hardcoded Blade block; they are now a declared schema and the
 * standard form renders them.
 */
final class ProxmoxConfigMigrationTest extends TestCase
{
    public function test_proxmox_declares_its_server_settings(): void
    {
        $module = new ProxmoxModule;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertInstanceOf(ModuleValidationInterface::class, $module);

        $fields = $module->configSchema('server');
        self::assertSame([
            'node', 'pool', 'vmid_min', 'vmid_max', 'backup_storage',
            'capacity_alert', 'ci_vendor', 'ipv4_pool', 'verify_tls',
        ], array_column($fields, 'name'));
        self::assertSame([], $module->configSchema('product'));
        self::assertSame('none', $module->credentialRequirement()['kind']);
    }

    public function test_the_standard_form_renders_the_declared_fields(): void
    {
        $page = $this->actingAs($this->admin())
            ->get(route('admin.config.servers'))
            ->getContent();

        self::assertStringContainsString('data-module-field="node"', $page);
        self::assertStringContainsString('name="settings[node]"', $page);
        self::assertStringNotContainsString('data-pve=', $page);
    }

    public function test_it_saves_and_coerces_the_settings(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $server = Server::query()->where('type', 'proxmox')->firstOrFail();

        self::assertSame('pve1', $server->settings['node']);
        self::assertSame(5000, $server->settings['vmid_min']);
        self::assertSame(5999, $server->settings['vmid_max']);
        self::assertSame(80, $server->settings['capacity_alert']);
        self::assertTrue($server->settings['verify_tls']);
        self::assertSame('203.0.113.10-203.0.113.40/24 gw 203.0.113.1', $server->settings['ipv4_pool']);
    }

    public function test_it_refuses_an_invalid_node(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => array_merge($this->payload()['settings'], ['node' => 'bad node']),
            ]))
            ->assertSessionHasErrors('settings');

        self::assertSame(0, Server::query()->where('type', 'proxmox')->count());
    }

    public function test_it_refuses_an_inverted_vmid_range(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => array_merge($this->payload()['settings'], ['vmid_min' => '0', 'vmid_max' => '5000']),
            ]))
            ->assertSessionHasErrors('settings');
    }

    public function test_it_refuses_an_invalid_ipv4_pool(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => array_merge($this->payload()['settings'], ['ipv4_pool' => 'not-a-range']),
            ]))
            ->assertSessionHasErrors('settings');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Proxmox',
            'hostname' => 'pve.example',
            'ip_address' => '203.0.113.30',
            'port' => 8006,
            'type' => 'proxmox',
            'active' => '1',
            'username' => 'pnlcs@pve!billing',
            'password' => '',
            'access_hash' => 'token-secret',
            'settings' => [
                'node' => 'pve1',
                'pool' => 'pnlcs',
                'vmid_min' => '5000',
                'vmid_max' => '5999',
                'backup_storage' => 'local',
                'capacity_alert' => '80',
                'ci_vendor' => 'local:snippets/pnlcs-vendor.yaml',
                'ipv4_pool' => '203.0.113.10-203.0.113.40/24 gw 203.0.113.1',
                'verify_tls' => '1',
            ],
        ], $overrides);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
