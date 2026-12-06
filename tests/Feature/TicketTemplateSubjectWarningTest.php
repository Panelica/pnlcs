<?php

use App\Models\Admin;
use App\Models\EmailTemplate;
use App\Services\TicketMailImportService;

/*
 * Outbound ticket mail carries the ticket number in its subject so replies
 * can be matched back to the ticket. A ticket template whose subject the
 * importer cannot match makes every reply open a new ticket, so saving one
 * now warns, while still saving.
 */

test('saving a ticket template subject without the ticket number warns, and saves anyway', function () {
    $admin = Admin::factory()->create();
    $template = EmailTemplate::create([
        'type' => 'support',
        'name' => 'ticket_reply_'.uniqid(),
        'subject' => '[Ticket #{ticket_id}] {ticket_subject}',
        'message' => 'body',
        'custom' => true,
        'language' => 'en',
    ]);

    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.email-templates.update', $template), [
            'subject' => 'We answered your question',
        ])
        ->assertRedirect()
        ->assertSessionHas('warning', __('admin.email_templates.subject_tid_warning'));

    expect($template->fresh()->subject)->toBe('We answered your question');

    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.email-templates.update', $template), [
            'subject' => '[Ticket #{ticket_id}] We answered',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');
});

test('a ticket template subject the importer cannot match warns even with the placeholder', function () {
    $admin = Admin::factory()->create();
    $template = EmailTemplate::create([
        'type' => 'support',
        'name' => 'ticket_reply_'.uniqid(),
        'subject' => '[Ticket #{ticket_id}] {ticket_subject}',
        'message' => 'body',
        'custom' => true,
        'language' => 'en',
    ]);

    // Carries {ticket_id}, but the importer wants the word Ticket in front of
    // the digits, so a reply to this subject would open a new ticket.
    $this->actingAs($admin, 'admin')
        ->put(route('admin.config.email-templates.update', $template), [
            'subject' => 'Update on #{ticket_id}',
        ])
        ->assertRedirect()
        ->assertSessionHas('warning', __('admin.email_templates.subject_tid_warning'));

    expect($template->fresh()->subject)->toBe('Update on #{ticket_id}')
        ->and(TicketMailImportService::threadsInSubject('Update on #551234'))->toBeFalse();
});
