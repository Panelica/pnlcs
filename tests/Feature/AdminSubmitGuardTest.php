<?php

use App\Models\Admin;

/*
 * The admin layout carries a submit guard: on form submit the pressed button
 * is disabled (and re-enabled after five seconds), so a double-click cannot
 * post the same form twice. The behaviour itself is JavaScript; what a test
 * can pin down is that the guard ships with the admin layout.
 */

test('the admin layout ships the double-submit guard', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('btn.disabled=true')
        ->assertSee('button[type=submit]');
});
