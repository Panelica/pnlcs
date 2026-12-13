<?php

use App\Mail\InvoiceCreatedMail;
use App\Mail\PaymentReminderMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Setting;
use App\Services\InvoiceGenerationService;
use App\Services\InvoiceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/*
 * The renewals prepared as drafts, checked by staff and then issued
 * (InvoiceGenerateAsDraft): a draft has no number and is not mailed, so one
 * thrown away leaves no hole in the series, and the numbers run in the order
 * they are issued, dated the day they are.
 */

function draftRunSettings(): void
{
    Setting::set('InvoiceGenerateAsDraft', '1');
    Setting::set('InvoiceNumberFormat', 'INV-{num}');
    Setting::set('InvoiceDueDays', '30');
    Setting::set('InvoiceDueEndOfMonth', '1');
    Setting::set('InvoiceDaysBeforeDue', '14');
    Setting::set('ProformaEnabled', '0');
}

function draftRunClient(string $name): Client
{
    $client = Client::factory()->create(['tax_exempt' => true, 'company_name' => $name]);
    Service::factory()->create([
        'client_id' => $client->id, 'status' => 'active', 'auto_renew' => true, 'billing_cycle' => 'Annually',
        'amount' => 100, 'next_due_date' => '2027-02-10',
        'product_id' => Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'type' => 'hosting', 'pay_type' => 'recurring'])->id,
    ]);

    return $client;
}

function draftRunAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

function draftRunPrepare(): void
{
    test()->travelTo(Carbon::parse('2027-02-01 06:00:00'));
    app(InvoiceGenerationService::class)->generateDueInvoices();
}

beforeEach(function () {
    draftRunSettings();
    Mail::fake();
    Invoice::factory()->create(['invoice_num' => 'INV-000007', 'type' => 'vat', 'status' => 'paid', 'date' => '2027-01-15']);
});

test('the run prepares drafts with no number, not mailed', function () {
    $client = draftRunClient('Rossi Ltd');

    draftRunPrepare();

    $draft = Invoice::where('client_id', $client->id)->sole();
    expect($draft->status)->toBe('draft')
        ->and($draft->invoice_num)->toBeNull();
    Mail::assertNotQueued(InvoiceCreatedMail::class);
});

test('with the setting off the run issues invoices as before', function () {
    Setting::set('InvoiceGenerateAsDraft', '0');
    $client = draftRunClient('Rossi Ltd');

    draftRunPrepare();

    expect(Invoice::where('client_id', $client->id)->sole())
        ->status->toBe('unpaid')
        ->invoice_num->toBe('INV-000008');
    Mail::assertQueued(InvoiceCreatedMail::class, 1);
});

test('drafts issued days later are numbered in turn, dated that day, due on the usual terms from it', function () {
    $first = draftRunClient('Bianchi Ltd');
    $second = draftRunClient('Verdi Ltd');
    draftRunPrepare();
    $this->travelTo(Carbon::parse('2027-03-03 10:00:00'));

    $this->actingAs(draftRunAdmin(), 'admin')
        ->post(route('admin.bulk.invoice-action'), ['action' => 'publish', 'invoice_ids' => Invoice::where('status', 'draft')->pluck('id')->all()])
        ->assertSessionHas('success');

    $issued = Invoice::whereIn('client_id', [$first->id, $second->id])->orderBy('id')->get();
    expect($issued->pluck('invoice_num')->all())->toBe(['INV-000008', 'INV-000009'])
        ->and($issued->pluck('status')->unique()->all())->toBe(['unpaid'])
        ->and($issued[0]->date->toDateString())->toBe('2027-03-03')
        ->and($issued[0]->due_date->toDateString())->toBe('2027-04-30');
    Mail::assertQueued(InvoiceCreatedMail::class, 2);
});

test('a due date set by hand on a draft moves by the days it waited', function () {
    $client = draftRunClient('Rossi Ltd');
    draftRunPrepare();
    $draft = Invoice::where('client_id', $client->id)->sole();
    $draft->update(['due_date' => '2027-02-20']);
    $this->travelTo(Carbon::parse('2027-02-04 10:00:00'));

    $issued = app(InvoiceService::class)->publishDraft($draft);

    expect($issued->date->toDateString())->toBe('2027-02-04')
        ->and($issued->due_date->toDateString())->toBe('2027-02-23');
});

test('a draft dated ahead keeps its date when it is issued', function () {
    $this->travelTo(Carbon::parse('2027-02-01 10:00:00'));
    $draft = app(InvoiceService::class)->createInvoice(Client::factory()->create(['tax_exempt' => true]), [
        ['description' => 'Consultancy', 'amount' => 100, 'taxed' => false],
    ], ['status' => 'draft', 'date' => '2027-02-10', 'due_date' => '2027-03-10']);

    $issued = app(InvoiceService::class)->publishDraft($draft);

    expect($issued->invoice_num)->toBe('INV-000008')
        ->and($issued->date->toDateString())->toBe('2027-02-10')
        ->and($issued->due_date->toDateString())->toBe('2027-03-10');
});

test('a draft thrown away leaves no hole, and its one-off charges wait for the next invoice', function () {
    $wrong = draftRunClient('Cancelled Ltd');
    $right = draftRunClient('Rossi Ltd');
    $charge = BillableItem::create(['client_id' => $wrong->id, 'description' => 'Migration', 'amount' => 50]);
    draftRunPrepare();
    $admin = draftRunAdmin();
    $thrownAway = Invoice::where('client_id', $wrong->id)->sole();
    expect($charge->refresh()->invoice_id)->toBe($thrownAway->id);

    $this->actingAs($admin, 'admin')->delete(route('admin.invoices.destroy-draft', $thrownAway))->assertSessionHas('success');
    $this->actingAs($admin, 'admin')->post(route('admin.invoices.publish', Invoice::where('client_id', $right->id)->sole()));

    expect(Invoice::find($thrownAway->id))->toBeNull()
        ->and($charge->refresh()->invoice_id)->toBeNull()
        ->and(Invoice::where('client_id', $right->id)->value('invoice_num'))->toBe('INV-000008');
});

test('a draft is only issued or thrown away: not paid, cancelled or mailed, and an issued invoice is not deleted', function () {
    $client = draftRunClient('Rossi Ltd');
    draftRunPrepare();
    $draft = Invoice::where('client_id', $client->id)->sole();
    $admin = draftRunAdmin();

    foreach (['paid', 'cancel', 'send'] as $action) {
        $this->actingAs($admin, 'admin')->post(route('admin.bulk.invoice-action'), ['action' => $action, 'invoice_ids' => [$draft->id]]);
    }
    $this->actingAs($admin, 'admin')->post(route('admin.invoices.send', $draft))->assertSessionHas('error');
    $this->actingAs($admin, 'admin')->post(route('admin.invoices.remind', $draft))->assertSessionHas('error');
    expect($draft->refresh()->status)->toBe('draft');
    Mail::assertNotQueued(InvoiceCreatedMail::class);
    Mail::assertNotQueued(PaymentReminderMail::class);

    $issued = Invoice::where('invoice_num', 'INV-000007')->sole();
    $this->actingAs($admin, 'admin')->delete(route('admin.invoices.destroy-draft', $issued))->assertSessionHas('error');
    $this->actingAs($admin, 'admin')->post(route('admin.bulk.invoice-action'), ['action' => 'delete_draft', 'invoice_ids' => [$issued->id]]);
    expect(Invoice::find($issued->id))->not->toBeNull();
});

test('staff see the drafts to check, with the buttons to issue or delete them', function () {
    $client = draftRunClient('Rossi Ltd');
    draftRunPrepare();
    $draft = Invoice::where('client_id', $client->id)->sole();
    $admin = draftRunAdmin();

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.index', ['status' => 'draft']))
        ->assertOk()->assertSee(__('admin.invoices.draft_number'))->assertSee('data-action="publish"', false);
    $this->actingAs($admin, 'admin')->get(route('admin.invoices.show', $draft))
        ->assertOk()->assertSee(route('admin.invoices.publish', $draft))->assertSee(route('admin.invoices.destroy-draft', $draft))
        ->assertDontSee(route('admin.invoices.cancel', $draft));
});

test('the setting is saved from the general settings page', function () {
    Setting::set('InvoiceGenerateAsDraft', '0');

    $this->actingAs(draftRunAdmin(), 'admin')
        ->get(route('admin.settings.general'))->assertOk()->assertSee('name="InvoiceGenerateAsDraft"', false);
    $this->actingAs(draftRunAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['InvoiceGenerateAsDraft' => '1'])
        ->assertSessionHasNoErrors();

    expect(Setting::get('InvoiceGenerateAsDraft'))->toBe('1');
});
