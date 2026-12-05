<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\RegistrarSettings;
use App\Models\Setting;

/*
 * default_registrar decides where a domain whose extension names no registrar
 * is registered (OrderService::registrarForTld) and looked up
 * (DomainAvailability). It could only be set in the database. The registrars
 * page now sets it, to a registrar that is switched on, or to none.
 */

function defaultRegistrarAdmin(array $permissions = ['manage_registrars']): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);
}

test('the registrars page sets the default registrar to one that is switched on, or to none', function () {
    RegistrarSettings::updateOrCreate(['registrar' => 'namecheap', 'setting' => 'visible'], ['value' => '1']);
    $admin = defaultRegistrarAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.config.registrars'))->assertOk()
        ->assertSee('name="default_registrar"', false)->assertSee('value="namecheap"', false);

    $this->actingAs($admin, 'admin')->post(route('admin.config.registrars.default'), ['default_registrar' => 'namecheap'])
        ->assertSessionHasNoErrors();
    expect(Setting::get('default_registrar'))->toBe('namecheap');

    $this->actingAs($admin, 'admin')->post(route('admin.config.registrars.default'), ['default_registrar' => '']);
    expect(Setting::get('default_registrar'))->toBe('');
});

test('a switched-off registrar, manual, or an unknown name cannot be the default', function () {
    $admin = defaultRegistrarAdmin();

    foreach (['namecheap', 'manual', 'nothing-here'] as $name) {
        $this->actingAs($admin, 'admin')->post(route('admin.config.registrars.default'), ['default_registrar' => $name])
            ->assertSessionHasErrors('default_registrar');
    }
    expect(Setting::get('default_registrar'))->toBeNull();
});

test('only staff who manage registrars can set it', function () {
    $this->actingAs(defaultRegistrarAdmin(['manage_settings']), 'admin')
        ->post(route('admin.config.registrars.default'), ['default_registrar' => ''])->assertForbidden();
});
