<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;

/*
 * tickets.department_id is a foreign key with no cascade, so deleting a
 * department that still held tickets raised a QueryException and the operator
 * got a 500. It is refused with the number in the way instead.
 */

function tdgAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

it('refuses to delete a department that still holds tickets, and says how many', function () {
    $department = TicketDepartment::create(['name' => 'Busy queue', 'hidden' => false, 'sort_order' => 1]);
    Ticket::factory()->count(2)->create([
        'client_id' => Client::factory()->create()->id,
        'department_id' => $department->id,
    ]);

    $this->actingAs(tdgAdmin(), 'admin')
        ->delete(route('admin.config.ticket-departments.destroy', $department))
        ->assertRedirect()
        ->assertSessionHas('error', __('admin.ticket_departments.in_use_by_tickets', ['name' => 'Busy queue', 'count' => 2]));

    expect(TicketDepartment::whereKey($department->id)->exists())->toBeTrue()
        ->and(Ticket::where('department_id', $department->id)->count())->toBe(2);
});

it('deletes a department with no tickets as before', function () {
    $department = TicketDepartment::create(['name' => 'Empty queue', 'hidden' => false, 'sort_order' => 1]);

    $this->actingAs(tdgAdmin(), 'admin')
        ->delete(route('admin.config.ticket-departments.destroy', $department))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(TicketDepartment::whereKey($department->id)->exists())->toBeFalse();
});

it('names the count in every locale the admin area ships complete', function (string $locale) {
    $message = __('admin.ticket_departments.in_use_by_tickets', ['name' => 'Sales', 'count' => 3], $locale);

    expect($message)->toContain('Sales', '3')
        ->not->toBe(__('admin.ticket_departments.in_use_by_tickets', ['name' => 'Sales', 'count' => 3], 'en'));
})->with(['de', 'pl', 'tr', 'zh']);
