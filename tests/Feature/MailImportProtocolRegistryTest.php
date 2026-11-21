<?php

use App\Models\Admin;
use App\Models\TicketDepartment;
use App\Services\Mail\MailImportProtocols;

/*
 * A module can provide a mailbox transport beyond IMAP/POP3 (the Gmail API,
 * say). Its protocol must appear in the department form, round-trip through
 * update, and a department already set to a protocol nothing provides any
 * more must be displayed, marked, rather than hidden.
 */

afterEach(function () {
    MailImportProtocols::flush();
});

test('a registered protocol appears in the form and round-trips', function () {
    MailImportProtocols::register('gmailapi', 'Gmail API (OAuth)');
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.ticket-departments'))
        ->assertOk()
        ->assertSee('value="gmailapi"', escape: false)
        ->assertSee('Gmail API (OAuth)');

    $department = TicketDepartment::create(['name' => 'Gmail '.uniqid(), 'hidden' => false, 'import_protocol' => 'gmailapi']);

    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.ticket-departments.update', $department), [
            'name' => $department->name,
            'import_protocol' => 'gmailapi',
        ])
        ->assertRedirect();

    expect($department->fresh()->import_protocol)->toBe('gmailapi');
});

test('an unregistered protocol is rejected loudly', function () {
    $admin = Admin::factory()->create();
    $department = TicketDepartment::create(['name' => 'Odd '.uniqid(), 'hidden' => false]);

    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.ticket-departments.update', $department), [
            'name' => $department->name,
            'import_protocol' => 'carrier-pigeon',
        ])
        ->assertSessionHasErrors(['import_protocol' => __('admin.ticket_departments.import_protocol_unknown')]);

    // The column defaults to imap; a rejected save leaves it untouched.
    expect($department->fresh()->import_protocol)->toBe('imap');
});

test('a stored protocol nothing provides is shown marked, not hidden', function () {
    $admin = Admin::factory()->create();
    TicketDepartment::create(['name' => 'Ghost '.uniqid(), 'hidden' => false, 'import_protocol' => 'gmailapi']);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.ticket-departments'))
        ->assertOk()
        ->assertSee('value="gmailapi"', escape: false)
        ->assertSee(__('admin.ticket_departments.import_protocol_unavailable'));
});
