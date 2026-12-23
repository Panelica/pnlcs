<?php

use App\Models\Admin;
use App\Models\Client;

/*
 * The stat cards on the client page are links to their tab on the same page.
 * Each tab URL must therefore appear at least twice in the document: once in
 * the tab bar and once on its card (three times for invoices, which both the
 * invoice count and the unpaid total point at).
 */

test('the client stat cards link to their tabs', function () {
    $admin = Admin::factory()->create();
    $client = Client::factory()->create();

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.show', $client))
        ->assertOk();

    $html = $response->getContent();

    foreach (['services' => 2, 'domains' => 2, 'invoices' => 3, 'tickets' => 2] as $tab => $times) {
        $url = route('admin.clients.show', ['client' => $client, 'tab' => $tab]);

        expect(substr_count($html, $url))->toBeGreaterThanOrEqual($times);
    }
});
