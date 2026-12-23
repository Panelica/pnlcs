<?php

use App\Models\Admin;

/*
 * Staff keep the ticket list open on a second screen. An auto-refresh picker
 * on the list header reloads the page on a timer; the choice is remembered
 * per browser (localStorage with a cookie fallback) and a ticked bulk
 * selection is re-ticked after the reload for the rows still on the page.
 * What a test can pin down is that the picker and its script ship with the
 * page.
 */

test('the ticket list ships the auto-refresh picker', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.index'))
        ->assertOk()
        ->assertSee('id="ticket-autorefresh"', escape: false)
        ->assertSee('Auto-refresh')
        ->assertSee('pn_tickets_autorefresh');
});
