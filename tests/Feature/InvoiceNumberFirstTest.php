<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\MassPaymentService;

/*
 * A series moved from another system has to go on from where it stopped
 * (1000000012 after 1000000011 issued in the old system), not start again at 1: the
 * first number of the invoice and the proforma series can be set.
 */

function firstNumberInvoice(string $number, string $type = 'vat'): Invoice
{
    return Invoice::factory()->create(['client_id' => Client::factory()->create()->id, 'invoice_num' => $number, 'type' => $type]);
}

beforeEach(function () {
    Setting::set('ProformaEnabled', '0');
    Setting::set('InvoiceNumberYearlyReset', '0');
});

test('the first number continues a series carried over from another system', function () {
    Setting::set('InvoiceNumberFormat', '1{num:9}');
    Setting::set('InvoiceNumberFirst', '12');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('1000000012');
});

test('with plain {num}, the first number is the whole number', function () {
    Setting::set('InvoiceNumberFormat', '{num}');
    Setting::set('InvoiceNumberFirst', '1000000012');
    $numbers = app(InvoiceService::class);

    expect($numbers->generateInvoiceNumber('vat'))->toBe('1000000012');

    firstNumberInvoice('1000000012');
    expect($numbers->generateInvoiceNumber('vat'))->toBe('1000000013');
});

test('once higher numbers exist, the series goes on from them', function () {
    Setting::set('InvoiceNumberFormat', '1{num:9}');
    Setting::set('InvoiceNumberFirst', '12');
    firstNumberInvoice('1000000020');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('1000000021');
});

test('an empty first number changes nothing', function () {
    Setting::set('InvoiceNumberFormat', 'INV-{num}');
    Setting::set('InvoiceNumberFirst', '');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('INV-000001');
});

test('the proforma series has its own first number', function () {
    Setting::set('InvoiceNumberFormat', '1{num:9}');
    Setting::set('InvoiceNumberFirst', '12');
    Setting::set('ProformaNumberFormat', 'PF-{num}');
    Setting::set('ProformaNumberFirst', '500');

    $numbers = app(InvoiceService::class);

    expect($numbers->generateInvoiceNumber('proforma'))->toBe('PF-000500')
        ->and($numbers->generateInvoiceNumber('vat'))->toBe('1000000012');
});

test('the first numbers are on the settings screen and are saved from it', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['manage_settings']])->id]);

    test()->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="InvoiceNumberFirst"', false)
        ->assertSee('name="ProformaNumberFirst"', false);

    test()->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['InvoiceNumberFirst' => '12', 'ProformaNumberFirst' => '3'])->assertRedirect();

    expect((string) Setting::get('InvoiceNumberFirst'))->toBe('12')
        ->and((string) Setting::get('ProformaNumberFirst'))->toBe('3');
});

test('the mass payment documents are no continuation and take no first number', function () {
    Setting::set('InvoiceNumberFirst', '1000000012');

    expect(app(InvoiceService::class)->nextInvoiceSequence(MassPaymentService::NUMBER_FORMAT, MassPaymentService::TYPE))->toBe(1);
});

test('a new year under the yearly reset starts at 1 once the series has passed the first number', function (string $format) {
    Setting::set('InvoiceNumberFormat', $format);
    Setting::set('InvoiceNumberYearlyReset', '1');
    Setting::set('InvoiceNumberFirst', '1500');
    $numbers = app(InvoiceService::class);

    // Last year the series went on from 1500 to 1742.
    test()->travelTo(now()->subYear());
    Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'type' => 'vat',
        'date' => now()->toDateString(),
        'invoice_num' => $numbers->renderInvoiceNumber($format, 1742),
    ]);
    test()->travelBack();

    expect($numbers->nextInvoiceSequence(null, 'vat'))->toBe(1);
})->with(['INV-{num}', '{year}{num}', '{num:1}/{year}']);

test('in its first year a reset series still starts at the first number', function () {
    Setting::set('InvoiceNumberFormat', 'INV-{num}');
    Setting::set('InvoiceNumberYearlyReset', '1');
    Setting::set('InvoiceNumberFirst', '1500');

    // Only numbers from before the move, below the first number.
    test()->travelTo(now()->subYear());
    Invoice::factory()->create(['client_id' => Client::factory()->create()->id, 'type' => 'vat', 'date' => now()->toDateString(), 'invoice_num' => 'INV-000012']);
    test()->travelBack();

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('INV-001500');
});
