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

test('the form keeps a stored sender and can clear it', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');
    $template = EmailTemplate::updateOrCreate(
        ['name' => 'Support Ticket Opened', 'language' => 'en'],
        ['type' => 'support', 'subject' => '[Ticket #{ticket_id}]', 'message' => 'body', 'from_name' => 'Desk', 'from_email' => 'desk@example.test'],
    );

    $this->get(route('admin.config.email-templates'))->assertOk()
        ->assertSee('name="from_email" value="desk@example.test"', false)
        ->assertSee('name="from_name" value="Desk"', false);

    $form = ['subject' => $template->subject, 'message' => 'body'];
    $this->put(route('admin.config.email-templates.update', $template), $form + ['from_name' => 'Desk', 'from_email' => 'not an address'])
        ->assertSessionHasErrors('from_email');
    $this->put(route('admin.config.email-templates.update', $template), $form + ['from_name' => '', 'from_email' => ''])
        ->assertSessionHasNoErrors();

    expect($template->fresh()->from_email)->toBeNull()->and($template->fresh()->from_name)->toBeNull();
});
