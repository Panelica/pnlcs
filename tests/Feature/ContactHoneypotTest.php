<?php

use App\Models\Ticket;
use App\Models\TicketDepartment;

/*
 * The contact form's honeypot (#698).
 *
 * `ContactController::submit()` has checked a `website_url` field since it was
 * written - and the form never had one, so the trap could not be sprung and
 * the check stopped nothing. The field is in the markup now: off the tab
 * order, hidden from screen readers, and out of the page by position rather
 * than by `display:none`, which the cruder form fillers look for.
 */
function contactDepartment(): TicketDepartment
{
    return TicketDepartment::factory()->create(['hidden' => false]);
}

test('the form carries the field the controller checks', function () {
    contactDepartment();

    $this->get(route('client.contact'))
        ->assertOk()
        ->assertSee('name="website_url"', false);
});

test('a filled honeypot opens no ticket and says nothing about why', function () {
    $department = contactDepartment();

    $this->post(route('client.contact.submit'), [
        'name' => 'A Bot',
        'email' => 'bot@example.com',
        'department_id' => $department->id,
        'subject' => 'Cheap backlinks',
        'message' => 'Buy now',
        'website_url' => 'http://spam.example',
    ])->assertSessionHas('success');

    expect(Ticket::count())->toBe(0);
});

test('a person who leaves it empty is let through', function () {
    $department = contactDepartment();

    $this->post(route('client.contact.submit'), [
        'name' => 'A Customer',
        'email' => 'customer@example.com',
        'department_id' => $department->id,
        'subject' => 'A question about billing',
        'message' => 'When is my invoice due?',
        'website_url' => '',
    ])->assertSessionHas('success');

    expect(Ticket::count())->toBe(1);
});
