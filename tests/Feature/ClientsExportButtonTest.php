<?php

use App\Models\Admin;

/*
 * The Export CSV button on the clients list once linked to
 * /admin/clients?export=csv - a parameter nothing reads, so the button just
 * re-rendered the list. It must point at the export route, and carry the
 * filters the list is currently showing.
 */

test('the clients list export button points at the export route', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index'))
        ->assertOk()
        ->assertSee('href="'.route('admin.clients.export').'"', false);
});

test('the clients list export button carries the active filter', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['status' => 'closed']))
        ->assertOk()
        ->assertSee('href="'.route('admin.clients.export', ['status' => 'closed']).'"', false);
});
