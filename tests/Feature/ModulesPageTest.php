<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\GatewaySettings;
use App\Models\Product;
use App\Models\RegistrarSettings;
use App\Models\Server;
use App\Models\Setting;
use App\Services\Module\ModuleRegistry;
use App\Services\Module\ModuleSwitchboard;

/*
 * Module switches on the server and SSL pages.
 *
 * Gateways, registrars and addons already had switches; those pages must flip
 * THOSE, so the checkout and domain search see the same thing they show.
 * Server and SSL modules have switches on their own pages, and may not be
 * turned off while anything uses them.
 */

function modulesAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

function toggleModule($test, Admin $admin, string $type, string $key, bool $on)
{
    return $test->actingAs($admin, 'admin')->post(
        route('admin.config.modules.toggle', [$type, $key]),
        ['active' => $on ? '1' : '0']
    );
}

test('the all-modules page is gone', function () {
    $this->actingAs(modulesAdmin(), 'admin')
        ->get('/admin/config/modules')
        ->assertNotFound();
});

test('switching a gateway writes the same setting the checkout reads', function () {
    $admin = modulesAdmin();

    toggleModule($this, $admin, 'gateway', 'banktransfer', true)->assertRedirect();
    expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'active')->first()->value)->toBe('1');

    toggleModule($this, $admin, 'gateway', 'banktransfer', false)->assertRedirect();
    expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'active')->first()->value)->toBe('0')
        ->and(app(ModuleRegistry::class)->usableGateways())->not->toContain('banktransfer');
});

test('switching a registrar writes the visibility the domain search reads', function () {
    toggleModule($this, modulesAdmin(), 'registrar', 'namecheap', true)->assertRedirect();

    expect(RegistrarSettings::where('registrar', 'namecheap')->where('setting', 'visible')->first()->value)->toBe('1');
});

test('an unused server module switched off disappears from the forms that choose one', function () {
    $admin = modulesAdmin();
    Server::whereRaw('LOWER(type) = ?', ['vultr'])->delete();
    Product::whereRaw('LOWER(server_type) = ?', ['vultr'])->update(['server_type' => null]);

    toggleModule($this, $admin, 'server', 'vultr', false)->assertSessionHas('success');

    expect(app(ModuleRegistry::class)->serverModuleNames())->not->toHaveKey('vultr')
        ->and(app(ModuleRegistry::class)->getServerModule('vultr'))->not->toBeNull();

    $this->actingAs($admin, 'admin')->get(route('admin.config.servers'))
        ->assertOk()
        ->assertDontSee('<option value="vultr"', false)
        ->assertSee('<option value="panelica"', false);

    toggleModule($this, $admin, 'server', 'vultr', true)->assertSessionHas('success');
    expect(app(ModuleRegistry::class)->serverModuleNames())->toHaveKey('vultr');
});

test('a server module in use cannot be switched off', function () {
    Server::factory()->create(['type' => 'hestiacp']);

    toggleModule($this, modulesAdmin(), 'server', 'hestiacp', false)->assertSessionHas('error');

    expect(app(ModuleRegistry::class)->isSwitchedOff('server', 'hestiacp'))->toBeFalse();
});

test('an ssl module in use by a product cannot be switched off', function () {
    Product::factory()->create(['ssl_module' => 'gogetssl']);

    toggleModule($this, modulesAdmin(), 'ssl', 'gogetssl', false)->assertSessionHas('error');

    expect(app(ModuleRegistry::class)->sslModuleNames())->toHaveKey('gogetssl');
});

test('the servers page offers the installed server modules, not a typed-in list', function () {
    $this->actingAs(modulesAdmin(), 'admin')->get(route('admin.config.servers'))
        ->assertOk()
        ->assertSee('<option value="proxmox"', false)
        ->assertSee('<option value="hestiacp"', false)
        // CyberPanel has no module; offering it created servers nothing could drive.
        ->assertDontSee('<option value="cyberpanel"', false);
});

test('a server that already carries a type keeps it choosable when editing', function () {
    Server::factory()->create(['type' => 'cyberpanel']);

    $this->actingAs(modulesAdmin(), 'admin')->get(route('admin.config.servers'))
        ->assertSee('<option value="cyberpanel"', false);
});

test('an unknown module is a 404 and changes nothing', function () {
    toggleModule($this, modulesAdmin(), 'gateway', 'nosuchgateway', true)->assertNotFound();
    toggleModule($this, modulesAdmin(), 'widget', 'stripe', true)->assertNotFound();

    expect(GatewaySettings::where('gateway', 'nosuchgateway')->exists())->toBeFalse();
});

test('an admin without settings permission cannot reach the server module page or toggles', function () {
    $admin = Admin::factory()->create([
        'role_id' => AdminRole::factory()->create(['name' => 'Tickets', 'permissions' => ['list_tickets']])->id,
    ]);

    $this->actingAs($admin, 'admin')->get(route('admin.config.server-modules'))->assertForbidden();
    toggleModule($this, $admin, 'gateway', 'banktransfer', true)->assertForbidden();
});

test('the ssl page switches an unused ssl module off and on', function () {
    $admin = modulesAdmin();
    Product::whereRaw('LOWER(ssl_module) = ?', ['gogetssl'])->update(['ssl_module' => null]);

    $this->actingAs($admin, 'admin')->post(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), ['active' => '0'])
        ->assertRedirect()->assertSessionHas('success');

    expect(app(ModuleRegistry::class)->sslModuleNames())->not->toHaveKey('gogetssl');

    $this->actingAs($admin, 'admin')->post(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), ['active' => '1'])
        ->assertRedirect()->assertSessionHas('success');

    expect(app(ModuleRegistry::class)->sslModuleNames())->toHaveKey('gogetssl');
});

test('an ssl module in use cannot be switched off from its page', function () {
    Product::factory()->create(['ssl_module' => 'gogetssl']);

    $usage = app(ModuleSwitchboard::class)->usage('ssl', 'gogetssl');

    $this->actingAs(modulesAdmin(), 'admin')
        ->get(route('admin.config.sslModules'))
        ->assertOk()
        ->assertSee(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), false)
        ->assertSee('disabled title="'.e(__('admin.modules.in_use_cannot_disable', ['count' => $usage])).'"', false);

    $this->actingAs(modulesAdmin(), 'admin')
        ->post(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), ['active' => '0'])
        ->assertRedirect()->assertSessionHas('error');

    expect(app(ModuleRegistry::class)->sslModuleNames())->toHaveKey('gogetssl');
});
test('the server modules page lists only server modules', function () {
    $this->actingAs(modulesAdmin(), 'admin')
        ->get(route('admin.config.server-modules'))
        ->assertOk()
        ->assertSee('data-module="server/panelica"', false)
        ->assertSee('fa-server', false)
        ->assertSee('gw-card', false)
        ->assertSee('<details', false)
        ->assertSee(e(__('common.status.active')), false)
        ->assertDontSee('data-module="gateway/stripe"', false)
        ->assertDontSee('data-module="ssl/gogetssl"', false)
        ->assertSee(e(__('admin.modules.type_server')));
});

test('a module switch asks for the permission of that module type\'s own page', function () {
    $admin = Admin::factory()->create([
        'role_id' => AdminRole::factory()->create(['name' => 'Settings only', 'permissions' => ['manage_settings']])->id,
    ]);

    toggleModule($this, $admin, 'gateway', 'banktransfer', true)->assertForbidden();
    toggleModule($this, $admin, 'registrar', 'namecheap', true)->assertForbidden();
    expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'active')->value('value'))->not->toBe('1')
        ->and(RegistrarSettings::where('registrar', 'namecheap')->where('setting', 'visible')->value('value'))->not->toBe('1');

    $gateways = Admin::factory()->create([
        'role_id' => AdminRole::factory()->create(['name' => 'Settings and gateways', 'permissions' => ['manage_settings', 'manage_gateways']])->id,
    ]);
    toggleModule($this, $gateways, 'gateway', 'banktransfer', true)->assertRedirect();
    expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'active')->value('value'))->toBe('1');
});

test('the server modules page shows the active modules first, the rest below', function () {
    $admin = modulesAdmin();
    Server::whereRaw('LOWER(type) = ?', ['vultr'])->delete();
    Product::whereRaw('LOWER(server_type) = ?', ['vultr'])->update(['server_type' => null]);
    toggleModule($this, $admin, 'server', 'vultr', false);
    toggleModule($this, $admin, 'server', 'panelica', true);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.server-modules'))
        ->assertOk()
        ->assertSeeInOrder([
            'class="modules-section"', e(__('common.status.active')), 'data-module="server/panelica"',
            'class="modules-section"', e(__('common.status.inactive')), 'data-module="server/vultr"',
        ], false);
});

test('the registrars page shows the active registrars first, the rest below', function () {
    $admin = modulesAdmin();
    toggleModule($this, $admin, 'registrar', 'namecheap', true);
    toggleModule($this, $admin, 'registrar', 'enom', false);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.registrars'))
        ->assertOk()
        ->assertSeeInOrder([
            'class="modules-section"', e(__('common.status.active')), 'Namecheap',
            'class="modules-section"', e(__('common.status.inactive')), 'Enom',
        ], false);
});

test('the add-ons page shows the active add-ons first, the rest below', function () {
    Setting::set('addon_staffboard_active', '1');
    Setting::set('addon_ksef_active', '0');

    $this->actingAs(modulesAdmin(), 'admin')
        ->get(route('admin.config.addons.modules'))
        ->assertOk()
        ->assertSeeInOrder([
            'class="modules-section"', e(__('common.status.active')), 'Staff Board',
            'class="modules-section"', e(__('common.status.inactive')), 'KSeF',
        ], false);
});

test('the gateways page shows the active gateways first, the rest below', function () {
    $admin = modulesAdmin();
    toggleModule($this, $admin, 'gateway', 'banktransfer', true);
    toggleModule($this, $admin, 'gateway', 'mollie', false);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.gateways'))
        ->assertOk()
        ->assertSeeInOrder([
            'class="modules-section"', e(__('common.status.active')), 'Bank Transfer',
            'class="modules-section"', e(__('common.status.inactive')), 'Mollie',
        ], false);
});

test('the ssl page leaves out a section with nothing in it', function () {
    $admin = modulesAdmin();
    Product::whereRaw('LOWER(ssl_module) = ?', ['gogetssl'])->update(['ssl_module' => null]);
    $this->actingAs($admin, 'admin')->post(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), ['active' => '0']);

    $html = $this->actingAs($admin, 'admin')->get(route('admin.config.sslModules'))->assertOk()->getContent();

    expect(substr_count($html, 'class="modules-section"'))->toBe(1)
        ->and($html)->toContain(e(__('common.status.inactive')).' <span');
});

test('each module page counts the modules in its sections', function (string $type, string $route, Closure $setUp) {
    $admin = modulesAdmin();
    $setUp($this, $admin);

    $rows = app(ModuleSwitchboard::class)->rowsFor($type);
    $active = $rows->filter(fn ($row) => $row->active)->count();
    $inactive = $rows->count() - $active;
    $heading = fn (string $status, int $count) => e(__($status)).' <span style="color:var(--pn-muted);font-weight:400;">('.$count.')</span>';

    expect($active)->toBeGreaterThan(0)->and($inactive)->toBeGreaterThan(0);

    $this->actingAs($admin, 'admin')->get(route($route))
        ->assertOk()
        ->assertSee($heading('common.status.active', $active), false)
        ->assertSee($heading('common.status.inactive', $inactive), false);
})->with([
    'server modules' => ['server', 'admin.config.server-modules', function ($test, $admin) {
        Server::whereRaw('LOWER(type) = ?', ['vultr'])->delete();
        Product::whereRaw('LOWER(server_type) = ?', ['vultr'])->update(['server_type' => null]);
        toggleModule($test, $admin, 'server', 'vultr', false);
        toggleModule($test, $admin, 'server', 'panelica', true);
    }],
    'add-ons' => ['addon', 'admin.config.addons.modules', function () {
        Setting::set('addon_staffboard_active', '1');
        Setting::set('addon_ksef_active', '0');
    }],
    'registrars' => ['registrar', 'admin.config.registrars', function ($test, $admin) {
        toggleModule($test, $admin, 'registrar', 'namecheap', true);
        toggleModule($test, $admin, 'registrar', 'enom', false);
    }],
    'gateways' => ['gateway', 'admin.config.gateways', function ($test, $admin) {
        toggleModule($test, $admin, 'gateway', 'banktransfer', true);
        toggleModule($test, $admin, 'gateway', 'mollie', false);
    }],
]);

test('the ssl page counts its one switched-off module under Inactive', function () {
    $admin = modulesAdmin();
    Product::whereRaw('LOWER(ssl_module) = ?', ['gogetssl'])->update(['ssl_module' => null]);
    $this->actingAs($admin, 'admin')->post(route('admin.config.sslModules.toggle', ['module' => 'gogetssl']), ['active' => '0']);

    $this->actingAs($admin, 'admin')->get(route('admin.config.sslModules'))
        ->assertOk()
        ->assertSee(e(__('common.status.inactive')).' <span style="color:var(--pn-muted);font-weight:400;">(1)</span>', false)
        ->assertDontSee(e(__('common.status.active')).' <span style="color:var(--pn-muted);font-weight:400;">', false);
});
