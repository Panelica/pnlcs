<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use Modules\Servers\HestiaCP\HestiaCPModule;
use Modules\Servers\Panelica\PanelicaModule;
use Modules\Servers\Proxmox\ProxmoxModule;
use Tests\TestCase;

final class ServerFormProfileMigrationTest extends TestCase
{
    public function test_the_built_in_profiles_are_declared_by_their_modules(): void
    {
        $proxmox = (new ProxmoxModule)->manifest()->serverForm;

        self::assertSame(8006, $proxmox?->port);
        self::assertTrue($proxmox?->username);
        self::assertFalse($proxmox?->nameservers);
        self::assertSame(__('proxmox.admin.token_id'), $proxmox?->usernameLabel);
        self::assertSame(__('proxmox.admin.token_secret'), $proxmox?->hashLabel);
        self::assertNotEmpty($proxmox?->hint);

        $panelica = (new PanelicaModule)->manifest()->serverForm;

        self::assertSame(8443, $panelica?->port);
        self::assertFalse($panelica?->username);
        self::assertSame('API Key', $panelica?->passwordLabel);
        self::assertSame('API Secret', $panelica?->hashLabel);

        $hestia = (new HestiaCPModule)->manifest()->serverForm;

        self::assertSame(8083, $hestia?->port);
        self::assertTrue($hestia?->username);
        self::assertSame('Access Key', $hestia?->hashLabel);
    }

    public function test_the_server_form_merges_the_declared_profiles_and_drops_the_hardcoded_ones(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin, 'admin')
            ->get(route('admin.config.servers'))
            ->assertOk()
            ->getContent();

        // The profiles reach the form as the module-declared JSON.
        self::assertStringContainsString('"panelica":{', $page);
        self::assertStringContainsString('"proxmox":{', $page);
        self::assertStringContainsString('"hestiacp":{', $page);
        self::assertStringContainsString('"passwordLabel":"API Key"', $page);
        self::assertStringContainsString('"hashLabel":"Access Key"', $page);

        // The old hardcoded entries are gone; the core no longer names them.
        self::assertStringNotContainsString('panelica: {', $page);
        self::assertStringNotContainsString('proxmox: {', $page);
        self::assertStringNotContainsString('hestiacp: {', $page);
    }
}
