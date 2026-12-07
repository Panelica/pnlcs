<?php

use App\Mail\RenewalNoticeMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\CancellationRequest;
use App\Models\Client;
use App\Models\Domain;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Services\InvoiceGenerationService;
use Carbon\Carbon;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * A monthly cycle: on the 15th a notice lists what the next billing day will
 * invoice, until the end of the month the customer can cancel, and on the 1st
 * each customer gets one invoice for everything due up to the end of the
 * month after.
 */

function rntSettings(): void
{
    Setting::set('ConsolidatedBillingDay', '1');
    Setting::set('ConsolidatedBillingMonths', '1');
    Setting::set('InvoiceDaysBeforeDue', '0');
    Setting::set('InvoiceDueDays', '30');
    Setting::set('InvoiceDueEndOfMonth', '1');
    Setting::set('RenewalNoticeDay', '15');
}

function rntService(Client $client, string $due, float $amount = 10.0, string $domain = 'example.it'): Service
{
    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => Product::factory()->create(['name' => 'Hosting Base', 'group_id' => ProductGroup::factory()->create()->id, 'tax' => false])->id,
        'status' => 'active', 'auto_renew' => true, 'billing_cycle' => 'Annually',
        'amount' => $amount, 'next_due_date' => $due, 'domain' => $domain,
    ]);
}

/** @return list<string> the item types and ids on the client's invoices */
function rntInvoices(Client $client): array
{
    return Invoice::where('client_id', $client->id)->orderBy('id')->get()
        ->map(fn ($i) => InvoiceItem::where('invoice_id', $i->id)->orderBy('id')->get()->map(fn ($it) => $it->type.'#'.$it->rel_id)->implode(','))
        ->all();
}

test('the billing day invoices everything due up to the end of the month after, due 30 days end of month', function () {
    rntSettings();
    $client = Client::factory()->create(['tax_exempt' => true]);
    $feb = rntService($client, '2027-02-20');
    $endOfMarch = rntService($client, '2027-03-31');
    $april = rntService($client, '2027-04-01');
    $this->travelTo(Carbon::parse('2027-02-01 06:00:00'));

    app(InvoiceGenerationService::class)->generateDueInvoices();

    expect(rntInvoices($client))->toBe(["Hosting#{$feb->id},Hosting#{$endOfMarch->id}"])
        ->and(Invoice::where('client_id', $client->id)->value('due_date')->toDateString())->toBe('2027-03-31');
});

test('between billing days nothing more is raised for what the next billing day covers', function () {
    rntSettings();
    $client = Client::factory()->create(['tax_exempt' => true]);
    rntService($client, '2027-04-10');

    foreach (['2027-02-01', '2027-02-15', '2027-02-28'] as $day) {
        $this->travelTo(Carbon::parse($day.' 06:00:00'));
        app(InvoiceGenerationService::class)->generateDueInvoices();
    }

    expect(Invoice::count())->toBe(0);
});

test('on the notice day each customer is sent what the next billing day will invoice', function () {
    rntSettings();
    Mail::fake();
    $client = Client::factory()->create(['tax_exempt' => true, 'email' => 'owner@example.it', 'billing_email' => 'accounts@example.it']);
    rntService($client, '2027-03-10', 25.0, 'shop.example.it');
    Domain::factory()->create(['client_id' => $client->id, 'domain' => 'example.it', 'next_due_date' => '2027-03-20', 'recurring_amount' => 12, 'payment_method' => 'banktransfer']);
    rntService($client, '2027-04-05', 30.0, 'later.example.it');
    $cancelled = rntService($client, '2027-03-12', 40.0, 'gone.example.it');
    CancellationRequest::create(['service_id' => $cancelled->id, 'type' => 'end_of_billing', 'reason' => 'no longer needed']);
    $this->travelTo(Carbon::parse('2027-01-15 09:30:00'));

    $this->artisan('pnlcs:renewal-notice')->assertSuccessful();

    Mail::assertQueued(RenewalNoticeMail::class, fn (RenewalNoticeMail $mail) => $mail->hasTo('accounts@example.it')
        && $mail->billingDay === '2027-02-01'
        && array_column($mail->lines, 'description') === ['Hosting Base — shop.example.it', 'example.it']
        && array_column($mail->lines, 'amount') === [25.0, 12.0]);
    Mail::assertQueuedCount(1);
});

test('the notice goes out once a month and only on its day', function () {
    rntSettings();
    Mail::fake();
    rntService(Client::factory()->create(['tax_exempt' => true]), '2027-03-10');

    $this->travelTo(Carbon::parse('2027-01-14 09:30:00'));
    $this->artisan('pnlcs:renewal-notice')->assertSuccessful();
    $this->travelTo(Carbon::parse('2027-01-15 09:30:00'));
    $this->artisan('pnlcs:renewal-notice')->assertSuccessful();
    $this->artisan('pnlcs:renewal-notice')->assertSuccessful();

    Mail::assertQueuedCount(1);
});

test('the notice, in Italian, names the billing day, the deadline, both ways to cancel and the domain', function () {
    rntSettings();
    $client = Client::factory()->create(['language' => 'it', 'first_name' => 'Jane']);
    $mail = new RenewalNoticeMail($client, [
        ['description' => 'Hosting Base — shop.example.it', 'due' => '10/03/2027', 'amount' => 25.0],
        ['description' => 'example.it', 'due' => '20/03/2027', 'amount' => 12.0, 'domain' => true],
    ], '2027-02-01');

    $html = $mail->locale('it')->render();

    expect($html)->toContain('Li fattureremo il '.Carbon::parse('2027-02-01')->format(date_fmt()))
        ->toContain('entro il '.Carbon::parse('2027-01-31')->format(date_fmt()))
        ->toContain('Dominio example.it')
        ->toContain('Hosting Base — shop.example.it')
        ->toContain('nella tua area clienti')
        ->toContain('Se lo preferisci, rispondi a questa email.')
        ->toContain('Gestisci i tuoi servizi');
});

test('the notice says whose renewals it lists, in the subject and above the list', function (array $names, string $expected) {
    rntSettings();
    $client = Client::factory()->create(['language' => 'en', ...$names]);
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $sent->append([$event->message->getSubject(), $event->message->getHtmlBody()]));

    Mail::to('accounts@example.it')->send(new RenewalNoticeMail($client, [['description' => 'Hosting Base', 'due' => '10/03/2027', 'amount' => 25.0]], '2027-02-01'));

    [$subject, $body] = $sent[0];
    expect($subject)->toContain($expected.': renewals we will invoice on')
        ->and($body)->toContain('<strong>'.$expected.'</strong>');
})->with([
    'a company' => [['company_name' => 'Example Trading Ltd', 'first_name' => 'Jane', 'last_name' => 'Doe'], 'Example Trading Ltd'],
    'a person' => [['company_name' => '', 'first_name' => 'Jane', 'last_name' => 'Doe'], 'Jane Doe'],
]);

test('the notice counts the tax the invoice will add, only on what is taxed', function () {
    rntSettings();
    Setting::set('TaxEnabled', '1');
    Setting::set('TaxInclusivePrices', '0');
    TaxRule::query()->delete();
    TaxRule::create(['name' => 'VAT', 'country' => 'IT', 'state' => '', 'tax_rate' => 22, 'is_default' => true]);
    $client = Client::factory()->create(['language' => 'it', 'country' => 'IT', 'state' => '', 'tax_exempt' => false]);

    $mail = new RenewalNoticeMail($client, [
        ['description' => 'Hosting Base', 'due' => '10/03/2027', 'amount' => 100.0],
        ['description' => 'Stamp duty', 'due' => '10/03/2027', 'amount' => 2.0, 'taxed' => false],
    ], '2027-02-01');

    expect($mail->totals())->toBe(['subtotal' => 102.0, 'tax' => 22.0, 'tax_rate' => 22.0, 'total' => 124.0])
        ->and($mail->locale('it')->render())
        ->toContain('Imponibile')
        ->toContain('IVA 22%')
        ->toContain('Totale IVA inclusa')
        ->toContain(money_fmt(124.0));
});

test('the notice adds no tax when none will be invoiced', function (array $clientState, array $settings) {
    rntSettings();
    Setting::set('TaxEnabled', '1');
    Setting::set('TaxInclusivePrices', '0');
    foreach ($settings as $key => $value) {
        Setting::set($key, $value);
    }
    TaxRule::query()->delete();
    TaxRule::create(['name' => 'VAT', 'country' => 'IT', 'state' => '', 'tax_rate' => 22, 'is_default' => true]);
    $client = Client::factory()->create(['language' => 'it', 'country' => 'IT', 'state' => '', 'tax_exempt' => false, ...$clientState]);

    $mail = new RenewalNoticeMail($client, [['description' => 'Hosting Base', 'due' => '10/03/2027', 'amount' => 100.0]], '2027-02-01');

    expect($mail->totals())->toBe(['subtotal' => 100.0, 'tax' => 0.0, 'tax_rate' => 0.0, 'total' => 100.0])
        ->and($mail->locale('it')->render())
        ->not->toContain('Imponibile')
        ->not->toContain('IVA inclusa');
})->with([
    'an exempt customer' => [['tax_exempt' => true], []],
    'a shop that charges no tax' => [[], ['TaxEnabled' => '0']],
    'prices that already include tax' => [[], ['TaxInclusivePrices' => '1']],
]);

test('a notice template rewritten by the operator is filled with the billing day, the deadline and the list', function () {
    EmailTemplate::updateOrCreate(['name' => 'Renewal Notice', 'language' => 'en'], [
        'type' => 'invoice', 'custom' => true, 'disabled' => false,
        'subject' => 'Invoice on {billing_date}, cancel by {cancel_by}',
        'message' => "Hello {client_name}\n{renewal_list}",
    ]);
    $client = Client::factory()->create(['first_name' => 'Ayse', 'last_name' => 'Yilmaz', 'language' => 'en']);
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, fn ($event) => $sent->append([$event->message->getSubject(), $event->message->getTextBody()]));

    Mail::to('ayse@example.com')->send(new RenewalNoticeMail($client, [['description' => 'example.it', 'due' => '20/03/2027', 'amount' => 12.0, 'domain' => true]], '2027-02-01'));

    [$subject, $body] = $sent[0];
    // The core puts the company name in front of every subject (BrandEmailSubject).
    expect($subject)->toEndWith('Invoice on '.Carbon::parse('2027-02-01')->format(date_fmt()).', cancel by '.Carbon::parse('2027-01-31')->format(date_fmt()))
        ->and($body)->toContain('Hello Ayse Yilmaz')
        ->toContain('20/03/2027  Domain example.it');
});

test('without a billing day the notice has nothing to give notice of', function () {
    Setting::set('ConsolidatedBillingDay', '0');
    Setting::set('RenewalNoticeDay', '15');
    Mail::fake();
    rntService(Client::factory()->create(['tax_exempt' => true]), '2027-02-10');
    $this->travelTo(Carbon::parse('2027-01-15 09:30:00'));

    $this->artisan('pnlcs:renewal-notice')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('the two settings are saved from General Settings and refused out of range', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ConsolidatedBillingMonths' => '1', 'RenewalNoticeDay' => '15'])->assertSessionHasNoErrors();
    expect(Setting::get('ConsolidatedBillingMonths'))->toBe('1')
        ->and(Setting::get('RenewalNoticeDay'))->toBe('15');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ConsolidatedBillingMonths' => '13', 'RenewalNoticeDay' => '29'])
        ->assertSessionHasErrors(['ConsolidatedBillingMonths', 'RenewalNoticeDay']);

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="ConsolidatedBillingMonths"', false)
        ->assertSee('name="RenewalNoticeDay"', false);
});
