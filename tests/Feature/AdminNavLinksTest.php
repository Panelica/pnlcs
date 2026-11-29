<?php

use App\Models\Admin;
use App\Models\AdminRole;

/*
 * The admin menu's "New ticket" and "Open ticket" went to the ticket list,
 * though staff can now open a ticket (#130); and nothing in the menu led back
 * to the dashboard - only the logo did.
 */

test('the menu leads to the dashboard and to opening a ticket', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['view_dashboard', 'list_tickets', 'reply_tickets']])->id]);

    $html = $this->actingAs($admin, 'admin')->get(route('admin.tickets.index'))->assertOk()->getContent();
    $nav = substr($html, (int) strpos($html, 'navbar-collapse'), 20000);

    expect(substr_count($nav, 'href="'.route('admin.tickets.create').'"'))->toBe(2)
        ->and($nav)->toContain('href="'.route('admin.dashboard').'"><i class="fas fa-home"></i> '.e(__('admin.sidebar.dashboard')));
});

test('the config menu leads to add-ons, server modules and all modules', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $html = $this->actingAs($admin, 'admin')->get(route('admin.dashboard'))->assertOk()->getContent();

    /*
     * The links are asserted as whole anchors, not as URLs appearing anywhere
     * in the page: route('admin.config.modules') is /admin/config/modules and
     * route('admin.config.server-modules') is /admin/config/modules/server, so
     * a bare toContain() on the first is satisfied by the second and passes
     * with the entry missing. Measured - that is exactly what it did.
     */
    $entry = fn (string $route, string $label): string =>
        '<a href="'.route($route).'">'.e($label).'</a>';

    expect($html)
        ->toContain($entry('admin.config.addons.modules', __('admin.nav.addon_modules')))
        ->toContain($entry('admin.config.server-modules', __('admin.modules.type_server')))
        ->toContain($entry('admin.config.modules', __('admin.nav.modules')));
});
