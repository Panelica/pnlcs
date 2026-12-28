<?php

use App\Mail\PaymentReminderMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Mail;

/**
 * Chasing an unpaid invoice.
 *
 * The reminders were sent by matching the due date to an exact day: seven days
 * before, three, one, then one, three and seven days after. A run that missed
 * a day — a deploy, a restart, a queue that was busy — skipped that reminder
 * for good, and nothing at all was sent once an invoice was more than a week
 * overdue. Thirty-seven invoices on this installation are past due, most of
 * them by months, and the last thing any of them heard was silence.
 */
function chaseInvoice(int $dueInDays, string $status = 'unpaid', bool $createdToday = false): Invoice
{
    $invoice = Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'status' => $status,
        'total' => 75,
        // Fixed: the factory picks a day in the last three months, and an
        // invoice that happens to be dated today is not reminded today.
        'date' => now()->subDays(60)->toDateString(),
        'due_date' => now()->addDays($dueInDays)->toDateString(),
    ]);

    // The command deliberately leaves an invoice alone on the day it was
    // issued. These fixtures represent documents the customer already had
    // time to receive; the same-day test opts into the opposite.
    if (! $createdToday) {
        $invoice->forceFill(['created_at' => now()->subDay()])->saveQuietly();
    }

    return $invoice;
}

test('an invoice is not reminded on the day it is issued', function () {
    Mail::fake();
    $invoice = chaseInvoice(7, 'unpaid', true);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertNothingQueued();
    expect($invoice->fresh()->reminder_stage)->toBeNull();
});

test('a draft created earlier is not reminded on the day it is issued', function () {
    Mail::fake();
    $invoice = chaseInvoice(3, 'draft');
    $invoice->forceFill(['invoice_num' => null, 'date' => now()->subDays(5)->toDateString(), 'due_date' => now()->subDays(2)->toDateString(), 'created_at' => now()->subDays(5)])->saveQuietly();
    app(InvoiceService::class)->publishDraft($invoice);
    $invoice->refresh();
    expect($invoice->status)->toBe('unpaid')
        ->and($invoice->due_date->toDateString())->toBe(now()->addDays(3)->toDateString());

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    Mail::assertNotQueued(PaymentReminderMail::class);

    $this->travel(1)->days();
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    Mail::assertQueued(PaymentReminderMail::class, 1);
});

test('the first reminder stage follows the setting', function () {
    Mail::fake();
    Setting::set('PaymentReminderFirstDays', '3');

    $invoice = chaseInvoice(7);

    // Seven days before due is outside the configured three-day window.
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    Mail::assertNothingQueued();

    $this->travel(4)->days();
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueued(PaymentReminderMail::class, 1);
    expect($invoice->fresh()->reminder_stage)->toBe('due3');
});

test('reminders can be configured to start only after the due date', function () {
    Mail::fake();
    Setting::set('PaymentReminderFirstDays', '0');

    $invoice = chaseInvoice(7);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    Mail::assertNothingQueued();

    // On the due date itself no early stage is active and it is not late yet.
    $this->travel(7)->days();
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    Mail::assertNothingQueued();

    $this->travel(1)->day();
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueued(PaymentReminderMail::class, 1);
    expect($invoice->fresh()->reminder_stage)->toBe('late1');
});

test('an invoice coming due is chased once, not every day', function () {
    Mail::fake();
    chaseInvoice(7);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueuedCount(1);
});

test('a reminder the cron slept through still goes out', function () {
    Mail::fake();

    // Seven-day notice was due yesterday and nothing ran.
    chaseInvoice(6);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueued(PaymentReminderMail::class);
});

test('an invoice long past due is chased once, not never', function () {
    Mail::fake();
    chaseInvoice(-45, 'overdue');

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueuedCount(1);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertQueuedCount(1);
});

test('the stages follow each other as the date passes', function () {
    Mail::fake();
    $invoice = chaseInvoice(7);

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    expect($invoice->fresh()->reminder_stage)->toBe('due7');

    $invoice->update(['due_date' => now()->addDay()->toDateString()]);
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    expect($invoice->fresh()->reminder_stage)->toBe('due1');

    $invoice->update(['due_date' => now()->subDays(3)->toDateString(), 'status' => 'overdue']);
    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();
    expect($invoice->fresh()->reminder_stage)->toBe('late3');

    Mail::assertQueuedCount(3);
});

test('a paid invoice is left in peace', function () {
    Mail::fake();
    chaseInvoice(-10, 'paid');

    $this->artisan('pnlcs:payment-reminders')->assertSuccessful();

    Mail::assertNothingQueued();
});
