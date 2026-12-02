<?php

use App\Mail\InvoicePaidMail;
use App\Models\Invoice;
use App\Models\Setting;
use App\Services\ProformaService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

$sendProformaPaidMail = static function (Invoice $proforma, ?Invoice $vat, ?string $transactionId): void {
    $email = $proforma->client?->billingEmail();

    if (! $email) {
        return;
    }

    try {
        Mail::to($email)->queue(new InvoicePaidMail($proforma, $transactionId, $vat));
    } catch (Throwable $e) {
        Log::error('Proforma: could not queue paid email for #'.$proforma->id.': '.$e->getMessage());
    }
};

/**
 * A paid proforma is not a tax document: issue the corresponding VAT invoice,
 * then re-fire InvoicePaid for it so the KSeF hook (and any other module)
 * sees the VAT invoice.
 *
 * The normal paid mail and the separate VAT-created mail are suppressed for
 * this flow. One message tells the customer the proforma is paid and carries
 * the VAT invoice. A top-up has no VAT invoice and keeps the ordinary paid
 * message; a supply whose VAT invoice could not be issued still gets that
 * ordinary confirmation rather than silence.
 */
add_hook('InvoicePaid', function (array $params) use ($sendProformaPaidMail): void {
    $invoice = $params['invoice'] ?? null;

    if (! $invoice instanceof Invoice) {
        return;
    }

    if (($invoice->type ?? 'vat') !== 'proforma') {
        return;
    }

    $hasSupply = ! $invoice->items()->where('type', 'AddFunds')->exists();
    $combined = Setting::get('ProformaCombinedPaidEmail', '0') === '1';
    $transactionId = $params['transactionId'] ?? null;

    try {
        $vat = app(ProformaService::class)->issueVatInvoice($invoice);

        if ($vat) {
            run_hook('InvoicePaid', ['invoice' => $vat, 'transactionId' => $transactionId]);

            if ($combined && $vat->wasRecentlyCreated) {
                $sendProformaPaidMail($invoice, $vat, $transactionId);
            }

            return;
        }

        if ($combined && $hasSupply) {
            $sendProformaPaidMail($invoice, null, $transactionId);
        }
    } catch (Throwable $e) {
        Log::error('Proforma: could not issue VAT invoice for #'.$invoice->id.': '.$e->getMessage());

        if ($combined && $hasSupply) {
            $sendProformaPaidMail($invoice, null, $transactionId);
        }
    }
});
