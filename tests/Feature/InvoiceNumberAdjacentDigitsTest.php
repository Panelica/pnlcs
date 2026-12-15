<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\InvoiceService;

/*
 * Digits immediately in front of {num} (#680).
 *
 * The sequence was read as the run of digits after the last non-digit of the
 * highest number issued. With a literal number in the format - "SD-20261{num:3}"
 * - or a date placeholder against the placeholder - "SD-{year}{num}" - that run
 * is the format and the sequence together, so the format counted itself:
 * SD-202610010 was read as sequence 202610010 and the next number came out as
 * SD-20261202610011. Those formats count by the text in front of {num} instead,
 * the way a {num} in the middle always has, with the date placeholders written
 * out so the prefix is what an issued number actually starts with.
 */

function adjInvoice(string $number, array $over = []): Invoice
{
    return Invoice::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'invoice_num' => $number,
        'type' => 'vat',
        ...$over,
    ]);
}

test('a literal number in front of {num} is not read as part of the sequence', function () {
    Setting::set('InvoiceNumberFormat', 'SD-20261{num:3}');
    adjInvoice('SD-202610010');

    $numbers = app(InvoiceService::class);
    $next = $numbers->nextInvoiceSequence();

    expect($next)->toBe(11)
        ->and($numbers->renderInvoiceNumber('SD-20261{num:3}', $next))->toBe('SD-20261011');
});

test('a year written against {num} counts by the year it was issued in', function () {
    Setting::set('InvoiceNumberFormat', 'SD-{year}{num}');
    $year = now()->format('Y');
    adjInvoice('SD-'.$year.'000007');
    // Last year's series does not raise this year's number.
    adjInvoice('SD-'.(now()->year - 1).'000300');

    expect(app(InvoiceService::class)->nextInvoiceSequence())->toBe(8);
});

test('{num} with a non-numeric prefix still continues the trailing series', function () {
    Setting::set('InvoiceNumberFormat', 'INV-{num}');
    adjInvoice('INV-000041');
    // Another shop's number, and an add-funds number: neither ends in the
    // series, and neither may hold the next number back.
    adjInvoice('AF-7f3a9b');

    expect(app(InvoiceService::class)->nextInvoiceSequence())->toBe(42);
});

test('{num} in the middle is unchanged', function () {
    Setting::set('InvoiceNumberFormat', 'INV-{num}-A');
    adjInvoice('INV-000005-A');

    expect(app(InvoiceService::class)->nextInvoiceSequence())->toBe(6);
});
