<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\ProformaService;
use Illuminate\Support\Facades\DB;

/*
 * A series moved from another system has to go on from where it stopped
 * (1000000012 after 1000000011 issued in WHMCS), not start again at 1: the
 * first number of the invoice and the proforma series can be set.
 *
 * The VAT invoice for a paid proforma is issued under the numbering lock, so
 * a payment confirmed twice at the same moment (the gateway's webhook and the
 * customer's return) cannot issue two, or give two documents one number.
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

test('a paid proforma gets one VAT invoice however often it is confirmed, and the lock is let go', function () {
    $proforma = firstNumberInvoice('PF-000001', 'proforma');
    $proformas = app(ProformaService::class);

    $first = $proformas->issueVatInvoice($proforma);
    $again = $proformas->issueVatInvoice($proforma->fresh());

    expect($first)->not->toBeNull()
        ->and($again->id)->toBe($first->id)
        ->and(Invoice::where('source_invoice_id', $proforma->id)->count())->toBe(1)
        ->and((int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [InvoiceService::numberLock()])->free)->toBe(1);
});

test('the numbering lock hands back what the callback returns and is let go after an exception', function () {
    expect(InvoiceService::withNumberLock(fn () => 'done'))->toBe('done');

    expect(fn () => InvoiceService::withNumberLock(fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    expect((int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [InvoiceService::numberLock()])->free)->toBe(1);
});
