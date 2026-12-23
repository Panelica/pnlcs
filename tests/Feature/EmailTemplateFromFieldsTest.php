<?php

use App\Models\Admin;
use App\Models\EmailTemplate;

/*
 * The email_templates table, the validation rule and the MessageSending
 * listener all read from_name and from_email, but no form could set them.
 * The template edit form now exposes both fields.
 */

test('the email template form exposes the from fields', function () {
    $admin = Admin::factory()->create();
    EmailTemplate::updateOrCreate(
        ['name' => 'Support Ticket Opened', 'language' => 'en'],
        [
            'type' => 'support',
            'subject' => '[Ticket #{tid}] {title}',
            'message' => 'body',
            'custom' => true,
        ],
    );

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.email-templates'))
        ->assertOk()
        ->assertSee('name="from_name"', escape: false)
        ->assertSee('name="from_email"', escape: false)
        ->assertSee(__('admin.email_templates.from_hint'));
});
