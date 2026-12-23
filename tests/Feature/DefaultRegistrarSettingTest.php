<?php

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\RegistrarSettings;
use App\Models\Setting;

/*
 * default_registrar decides where a domain whose extension names no registrar
 * is registered (OrderService::registrarForTld) and looked up
 * (DomainAvailability). The Domains tab of the settings page sets it, to a
 * registrar that is switched on, or to none.
 */

function defaultRegistrarAdmin(array $permissions = ['manage_settings']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

test('the domains settings set the default registrar to one that is switched on, or to none', function () {
    RegistrarSettings::updateOrCreate(['registrar' => 'namecheap', 'setting' => 'visible'], ['value' => '1']);
    $admin = defaultRegistrarAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="default_registrar"', false)->assertSee('value="namecheap"', false);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['default_registrar' => 'namecheap'])
        ->assertSessionHasNoErrors();
    expect(Setting::get('default_registrar'))->toBe('namecheap');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['default_registrar' => ''])
        ->assertSessionHasNoErrors();
    expect((string) Setting::get('default_registrar'))->toBe('');
});

test('a chosen registrar that is switched off stays chosen when something else is saved', function () {
    Setting::set('default_registrar', 'namecheap');
    $admin = defaultRegistrarAdmin();

    // The page offers it, marked, so the browser posts it back.
    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSeeInOrder(['name="default_registrar"', 'value="namecheap" selected', __('common.status.inactive')], false);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['CompanyName' => 'Shop', 'default_registrar' => 'namecheap'])
        ->assertSessionHasNoErrors();
    expect(Setting::get('default_registrar'))->toBe('namecheap')
        ->and(ActivityLog::where('description', 'like', 'Default registrar set to%')->exists())->toBeFalse();

    // Another one that is off is still refused, and none is still a choice.
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['default_registrar' => 'enom'])
        ->assertSessionHasErrors('default_registrar');
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['default_registrar' => ''])
        ->assertSessionHasNoErrors();
    expect((string) Setting::get('default_registrar'))->toBe('')
        ->and(ActivityLog::where('description', 'Default registrar set to none')->exists())->toBeTrue();
});

test('the registrars page no longer carries the selector', function () {
    $admin = defaultRegistrarAdmin(['manage_registrars']);

    $this->actingAs($admin, 'admin')->get(route('admin.config.registrars'))->assertOk()
        ->assertDontSee('name="default_registrar"', false);
});

test('a switched-off registrar, manual, or an unknown name cannot be the default', function () {
    $admin = defaultRegistrarAdmin();

    foreach (['namecheap', 'manual', 'nothing-here'] as $name) {
        $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['default_registrar' => $name])
            ->assertSessionHasErrors('default_registrar');
    }
    expect(Setting::get('default_registrar'))->toBeNull();
});

test('only staff who manage settings can set it', function () {
    $this->actingAs(defaultRegistrarAdmin(['manage_registrars']), 'admin')
        ->post(route('admin.settings.general.update'), ['default_registrar' => ''])->assertForbidden();
});

test('a theme copy of the registrars page from before the move still opens and saves', function () {
    RegistrarSettings::updateOrCreate(['registrar' => 'namecheap', 'setting' => 'visible'], ['value' => '1']);
    Setting::set('default_registrar', 'namecheap');
    $admin = defaultRegistrarAdmin(['manage_registrars', 'manage_settings']);

    // What such a copy reads and where it posts to.
    $this->actingAs($admin, 'admin')->get(route('admin.config.registrars'))->assertOk()
        ->assertViewHas('defaultRegistrar', 'namecheap');
    $this->actingAs($admin, 'admin')->post(route('admin.config.registrars.default'), ['default_registrar' => ''])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect((string) Setting::get('default_registrar'))->toBe('');

    // The choice belongs to staff who manage settings, from there as well.
    $this->actingAs(defaultRegistrarAdmin(['manage_registrars']), 'admin')
        ->post(route('admin.config.registrars.default'), ['default_registrar' => 'namecheap'])->assertForbidden();
    expect((string) Setting::get('default_registrar'))->toBe('');
});
