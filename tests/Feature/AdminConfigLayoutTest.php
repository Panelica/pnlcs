<?php

use App\Models\Admin;
use App\Models\AdminRole;

function configLayoutAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

test('the add-ons page uses the same collapsible card layout as payment gateways', function () {
    $this->actingAs(configLayoutAdmin(), 'admin')
        ->get(route('admin.config.addons.modules'))
        ->assertOk()
        ->assertSee(e(__('admin.addon_modules.title')))
        ->assertSee('gw-card', false)
        ->assertSee('<details', false)
        ->assertSee('fa-puzzle-piece', false)
        ->assertSee('grid-template-columns:repeat(auto-fill,minmax(320px,1fr))', false);
});

test('the SSL module page uses the same collapsible card layout and is not full width', function () {
    $this->actingAs(configLayoutAdmin(), 'admin')
        ->get(route('admin.config.sslModules'))
        ->assertOk()
        ->assertSee(e(__('admin.ssl_modules.title')))
        ->assertSee('gw-card', false)
        ->assertSee('<details', false)
        ->assertSee('grid-template-columns:repeat(auto-fill,minmax(320px,1fr))', false);
});
