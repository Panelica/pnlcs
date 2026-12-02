<?php

use App\Events\InvoicePaid;
use App\Mail\InvoiceCreatedMail;
use App\Mail\InvoicePaidMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Setting;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Mail;

function proformaPaidMailInvoice(Client $client, string $type = 'Hosting', float $amount = 10): Invoice
{
    $invoice = Invoice::factory()->create([
        'client_id' => $client->id,
        'invoice_num' => 'PRO-EMAIL-'.uniqid(),
        'type' => 'proforma',
        'status' => 'unpaid',
        'subtotal' => $amount,
        'total' => $amount,
        'tax' => 0,
        'due_date' => now()->addDay(),
    ]);

    InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'client_id' => $client->id,
        'type' => $type,
        'rel_id' => 0,
        'description' => $type,
        'amount' => $amount,
        'taxed' => false,
    ]);

    return $invoice;
}

function proformaPaidMailClient(): Client
{
    return Client::factory()->create(['email' => 'proforma-mail@example.test']);
}

beforeEach(function () {
    require app_path('Hooks/proforma.php');
    Setting::set('ProformaCombinedPaidEmail', '1');
    Mail::fake();
});

it('sends one email when a proforma is paid and the VAT invoice is issued', function () {
    $client = proformaPaidMailClient();
    $proforma = proformaPaidMailInvoice($client);

    app(PaymentService::class)->applyPayment($proforma->fresh(), 'banktransfer', 'TX-PRO-MAIL-1', 10.0);

    $vat = Invoice::where('source_invoice_id', $proforma->id)->firstOrFail();

    Mail::assertQueuedCount(1);
    Mail::assertQueued(InvoicePaidMail::class, function (InvoicePaidMail $mail) use ($client, $proforma, $vat) {
        return $mail->invoice->is($proforma)
            && $mail->vatInvoice?->is($vat)
            && $mail->hasTo($client->billingEmail());
    });
    Mail::assertNotQueued(InvoiceCreatedMail::class);

    expect($vat->type)->toBe('vat')
        ->and(trim((string) $vat->notes))->toContain($proforma->invoice_num);
});

it('puts both documents and the VAT invoice attachment in the combined email', function () {
    $client = proformaPaidMailClient();
    $proforma = proformaPaidMailInvoice($client);
    $vat = Invoice::factory()->create([
        'client_id' => $client->id,
        'invoice_num' => 'VAT-EMAIL-1',
        'type' => 'vat',
        'status' => 'paid',
        'source_invoice_id' => $proforma->id,
        'subtotal' => 10,
        'total' => 10,
        'date_paid' => now(),
    ]);

    $mail = new InvoicePaidMail($proforma, 'TX-PRO-MAIL-4', $vat);

    expect($mail->envelope()->subject)
        ->toContain($proforma->invoice_num)
        ->toContain($vat->invoice_num)
        ->and($mail->render())
        ->toContain(__('email.proforma_paid.received', ['proforma' => $proforma->invoice_num], $client->language))
        ->toContain(__('email.proforma_paid.vat_ready', ['invoice' => $vat->invoice_num], $client->language))
        ->and($mail->attachments())->toHaveCount(1);
});

it('keeps two separate emails by default', function () {
    Setting::set('ProformaCombinedPaidEmail', '0');
    $client = proformaPaidMailClient();
    $proforma = proformaPaidMailInvoice($client);

    app(PaymentService::class)->applyPayment($proforma->fresh(), 'banktransfer', 'TX-PRO-MAIL-5', 10.0);

    $vat = Invoice::where('source_invoice_id', $proforma->id)->firstOrFail();

    Mail::assertQueuedCount(2);
    Mail::assertQueued(InvoicePaidMail::class, function (InvoicePaidMail $mail) use ($proforma) {
        return $mail->invoice->is($proforma) && $mail->vatInvoice === null;
    });
    Mail::assertQueued(InvoiceCreatedMail::class, function (InvoiceCreatedMail $mail) use ($vat) {
        return $mail->invoice->is($vat);
    });
});
it('does not send the combined email again when the paid event repeats', function () {
    $client = proformaPaidMailClient();
    $proforma = proformaPaidMailInvoice($client);

    app(PaymentService::class)->applyPayment($proforma->fresh(), 'banktransfer', 'TX-PRO-MAIL-2', 10.0);
    event(new InvoicePaid($proforma->fresh(), 'TX-PRO-MAIL-2'));

    Mail::assertQueuedCount(1);
});

it('keeps the ordinary paid email for a top-up proforma with no VAT invoice', function () {
    $client = proformaPaidMailClient();
    $proforma = proformaPaidMailInvoice($client, 'AddFunds', 100);

    app(PaymentService::class)->applyPayment($proforma->fresh(), 'banktransfer', 'TX-PRO-MAIL-3', 100.0);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(InvoicePaidMail::class, function (InvoicePaidMail $mail) use ($proforma) {
        return $mail->invoice->is($proforma) && $mail->vatInvoice === null;
    });
    expect(Invoice::where('source_invoice_id', $proforma->id)->exists())->toBeFalse();
});
