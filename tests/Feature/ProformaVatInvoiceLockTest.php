<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\ProformaService;
use Illuminate\Support\Facades\DB;

/*
 * The VAT invoice for a paid proforma is issued under the numbering lock, so
 * a payment confirmed twice at the same moment (the gateway's webhook and the
 * customer's return) cannot issue two, or give two documents one number.
 */

beforeEach(function () {
    Setting::set('ProformaEnabled', '0');
});

test('a paid proforma gets one VAT invoice however often it is confirmed, and the lock is let go', function () {
    $proforma = Invoice::factory()->create(['client_id' => Client::factory()->create()->id, 'invoice_num' => 'PF-000001', 'type' => 'proforma']);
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
