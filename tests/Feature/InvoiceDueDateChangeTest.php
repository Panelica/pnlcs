<?php

use App\Mail\PaymentReminderMail;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/*
 * An extension agreed with the customer: staff moves the due date of an
 * invoice still to be paid from its page. Reminders, suspension and card
 * charges read the due date, so they follow the new one.
 */

function dueDateAdmin(array $permissions = []): Admin
{
    $role = $permissions === []
        ? AdminRole::factory()->fullAdmin()->create()
        : AdminRole::factory()->create(['permissions' => $permissions]);

    return Admin::factory()->create(['role_id' => $role->id]);
}

test('an extension moves the due date of an unpaid invoice, takes it out of overdue and is logged', function () {
    $invoice = Invoice::factory()->create(['date' => '2027-02-01', 'due_date' => '2027-03-31', 'status' => 'overdue']);
    $this->travelTo(Carbon::parse('2027-04-05 10:00:00'));

    $this->actingAs(dueDateAdmin(), 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-04-30'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect($invoice->refresh()->due_date->toDateString())->toBe('2027-04-30')
        ->and($invoice->status->value ?? $invoice->status)->toBe('unpaid')
        ->and(ActivityLog::where('invoice_id', $invoice->id)->latest('id')->value('description'))
        ->toContain(Carbon::parse('2027-04-30')->format(date_fmt()));
});

test('the reminders start again for the new date', function () {
    Mail::fake();
    $this->travelTo(Carbon::parse('2027-03-29 10:00:00'));
    $invoice = Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'date' => '2027-02-01', 'due_date' => '2027-03-31', 'status' => 'unpaid', 'reminder_stage' => 'due3',
    ]);

    $this->actingAs(dueDateAdmin(), 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-04-30'])
        ->assertSessionHas('success');
    expect($invoice->refresh()->reminder_stage)->toBeNull();

    $this->travelTo(Carbon::parse('2027-04-28 10:00:00'));
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueued(PaymentReminderMail::class, 1);
    expect($invoice->refresh()->reminder_stage)->toBe('due3');
});

test('an overdue invoice moved to a date still in the past stays overdue', function () {
    $invoice = Invoice::factory()->create(['date' => '2027-02-01', 'due_date' => '2027-03-01', 'status' => 'overdue']);
    $this->travelTo(Carbon::parse('2027-04-05 10:00:00'));

    $this->actingAs(dueDateAdmin(), 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-03-31'])
        ->assertSessionHas('success');

    expect($invoice->refresh()->due_date->toDateString())->toBe('2027-03-31')
        ->and($invoice->status->value ?? $invoice->status)->toBe('overdue');
});

test('the due date of a settled invoice stays as it is', function (string $status) {
    $invoice = Invoice::factory()->create(['date' => '2027-02-01', 'due_date' => '2027-03-31', 'status' => $status]);

    $this->actingAs(dueDateAdmin(), 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-04-30'])
        ->assertSessionHas('error');

    expect($invoice->refresh()->due_date->toDateString())->toBe('2027-03-31');
})->with(['paid', 'cancelled', 'refunded']);

test('a due date before the invoice date is refused', function () {
    $invoice = Invoice::factory()->create(['date' => '2027-02-01', 'due_date' => '2027-03-31', 'status' => 'unpaid']);

    $this->actingAs(dueDateAdmin(), 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-01-15'])
        ->assertSessionHasErrors('due_date');

    expect($invoice->refresh()->due_date->toDateString())->toBe('2027-03-31');
});

test('an admin who may only view invoices cannot move a due date, and is not shown the form', function () {
    $invoice = Invoice::factory()->create(['date' => '2027-02-01', 'due_date' => '2027-03-31', 'status' => 'unpaid']);
    $viewer = dueDateAdmin(['view_invoices']);

    $this->actingAs($viewer, 'admin')
        ->put(route('admin.invoices.due-date', $invoice), ['due_date' => '2027-04-30'])
        ->assertForbidden();
    $this->actingAs($viewer, 'admin')->get(route('admin.invoices.show', $invoice))
        ->assertOk()->assertDontSee(route('admin.invoices.due-date', $invoice), false);
    $this->actingAs(dueDateAdmin(), 'admin')->get(route('admin.invoices.show', $invoice))
        ->assertOk()->assertSee(route('admin.invoices.due-date', $invoice), false);

    expect($invoice->refresh()->due_date->toDateString())->toBe('2027-03-31');
});
