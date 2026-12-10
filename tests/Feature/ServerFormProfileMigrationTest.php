<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\ConfigController;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Server;
use App\Services\Module\ModuleRegistry;
use Modules\Servers\AaPanel\AaPanelModule;
use Modules\Servers\CPanel\CPanelModule;
use Modules\Servers\DirectAdmin\DirectAdminModule;
use Modules\Servers\HestiaCP\HestiaCPModule;
use Modules\Servers\Panelica\PanelicaModule;
use Modules\Servers\Plesk\PleskModule;
use Modules\Servers\Proxmox\ProxmoxModule;
use Modules\Servers\Vultr\VultrModule;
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

        $cpanel = (new CPanelModule)->manifest()->serverForm;

        self::assertSame(2087, $cpanel?->port);
        self::assertTrue($cpanel?->username);
        self::assertSame('API Token', $cpanel?->hashLabel);

        $plesk = (new PleskModule)->manifest()->serverForm;

        self::assertSame(8443, $plesk?->port);
        self::assertSame('API Key', $plesk?->hashLabel);

        $directadmin = (new DirectAdminModule)->manifest()->serverForm;

        self::assertSame(2222, $directadmin?->port);
        self::assertSame('Login Key', $directadmin?->hashLabel);

        $aapanel = (new AaPanelModule)->manifest()->serverForm;

        self::assertSame(8888, $aapanel?->port);
        self::assertFalse($aapanel?->username);
        self::assertFalse($aapanel?->nameservers);

        $vultr = (new VultrModule)->manifest()->serverForm;

        self::assertSame(443, $vultr?->port);
        self::assertFalse($vultr?->username);
        self::assertSame('API Key', $vultr?->hashLabel);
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

        foreach (['cpanel', 'plesk', 'directadmin', 'aapanel', 'vultr'] as $type) {
            self::assertStringContainsString('"'.$type.'":{', $page);
        }

        // The old hardcoded entries are gone; the core no longer names them.
        foreach (['panelica', 'proxmox', 'hestiacp', 'cpanel', 'plesk', 'directadmin', 'aapanel', 'vultr'] as $type) {
            self::assertStringNotContainsString($type.': {', $page);
        }

        // CyberPanel has no module to declare anything, and the form still has
        // to describe it for a server created before the type list came from
        // the modules.
        self::assertStringContainsString('cyberpanel: { port: 8090', $page);
        self::assertSame(8090, ConfigController::defaultServerPort('cyberpanel'));
    }

    public function test_a_switched_off_module_still_describes_its_fields(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        // A server keeps its type choosable, so the page has to label its
        // fields even once the module behind it is switched off; otherwise
        // editing it offered port 8443 and the generic hash label.
        Server::factory()->create(['type' => 'cpanel']);
        app(ModuleRegistry::class)->switchOff('server', 'cpanel', true);

        $page = $this->actingAs($admin, 'admin')
            ->get(route('admin.config.servers'))
            ->assertOk()
            ->getContent();

        // Still choosable, because the server holds the type.
        self::assertStringContainsString('<option value="cpanel"', $page);
        self::assertStringContainsString('"cpanel":{', $page);
        self::assertStringContainsString('"hashLabel":"API Token"', $page);
    }
}
