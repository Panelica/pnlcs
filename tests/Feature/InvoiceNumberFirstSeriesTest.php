<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Setting;
use App\Services\InvoiceService;

/*
 * {num} at the front of the scheme: "1/2026", "2/2026" - the way Italian
 * invoice registers, among others, are numbered. With nothing in front of
 * {num} to count by, the next number was taken from the highest row id, so the
 * series skipped whatever else had been stored, and two drafts issued one
 * after the other were given the same number.
 */

beforeEach(function () {
    $this->travelTo('2027-02-01 10:00:00');
    Setting::set('ProformaEnabled', '0');
    Setting::set('InvoiceNumberYearlyReset', '0');
});

function numberFirstInvoice(?string $number, string $date = '2027-01-15', array $over = []): Invoice
{
    return Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'invoice_num' => $number,
        'type' => 'vat',
        'date' => $date,
        ...$over,
    ]);
}

test('a number-first series continues from the highest number issued', function () {
    Setting::set('InvoiceNumberFormat', '{num:1}/{year}');
    numberFirstInvoice('9/2027');
    numberFirstInvoice('10/2027');
    // Neither a proforma nor a draft without a number is part of the series.
    numberFirstInvoice('PRO-000300', over: ['type' => 'proforma']);
    numberFirstInvoice(null, over: ['status' => 'draft']);

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('11/2027');
});

test('the first invoice of a number-first series is number one', function () {
    Setting::set('InvoiceNumberFormat', '{num:1}/A');
    numberFirstInvoice('INV-000041');
    // Another register, and a number that only ends like this one.
    numberFirstInvoice('7/B');
    numberFirstInvoice('X7/A');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('1/A');
});

test('drafts issued one after the other never share a number', function () {
    Setting::set('InvoiceNumberFormat', '{num:1}/A');
    $drafts = collect(range(1, 3))->map(function () {
        $draft = numberFirstInvoice(null, over: ['status' => 'draft']);
        InvoiceItem::create([
            'invoice_id' => $draft->id, 'client_id' => $draft->client_id, 'type' => 'Item',
            'rel_id' => 0, 'description' => 'Line', 'amount' => 10, 'taxed' => false,
        ]);

        return $draft;
    });

    $drafts->each(fn (Invoice $draft) => app(InvoiceService::class)->publishDraft($draft));

    expect($drafts->map(fn (Invoice $draft) => $draft->fresh()->invoice_num)->all())->toBe(['1/A', '2/A', '3/A']);
});

test('a year behind the number starts the series again without the reset', function () {
    Setting::set('InvoiceNumberFormat', '{num:1}/{year}');
    numberFirstInvoice('214/2026', '2026-12-30');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('1/2027');
});

test('the yearly reset applies to a number-first series', function (string $reset, string $next) {
    Setting::set('InvoiceNumberFormat', '{num:1}/A');
    Setting::set('InvoiceNumberYearlyReset', $reset);
    numberFirstInvoice('214/A', '2026-12-30');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe($next);
})->with([
    'on' => ['1', '1/A'],
    'off' => ['0', '215/A'],
]);

test('digits or wildcards behind the number are not read as part of it', function () {
    Setting::set('InvoiceNumberFormat', '{num:1}_{yy}');
    numberFirstInvoice('12_27');
    numberFirstInvoice('99-27');

    expect(app(InvoiceService::class)->generateInvoiceNumber('vat'))->toBe('13_27');
});
