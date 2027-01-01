<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Events\InvoiceCreated;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Support\BusinessClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Issues the VAT invoice for a paid proforma.
 *
 * When the proforma scheme is enabled, new invoices are proformas. Paying a
 * proforma replaces it with a VAT invoice: same items and totals, the next
 * number in the VAT series, and a link back to the source proforma.
 */
class ProformaService
{
    public function __construct(private readonly BusinessClock $clock) {}

    /**
     * Issue (once) the VAT invoice for a paid proforma.
     */
    public function issueVatInvoice(Invoice $proforma): ?Invoice
    {
        if (($proforma->type ?? 'vat') !== 'proforma') {
            return null;
        }

        // A top-up is a payment on account, not a supply: there is nothing to
        // invoice yet, so no VAT invoice is issued. The money becomes credit,
        // and VAT is charged on the services that credit later pays.
        if ($proforma->items()->where('type', 'AddFunds')->exists()) {
            return null;
        }

        $existing = Invoice::where('source_invoice_id', $proforma->id)->first();
        if ($existing) {
            return $existing;
        }

        try {
            // Under the numbering lock: two receipts issued at the same moment
            // could otherwise read the same highest number and both take it, and
            // a payment confirmed twice at once (the gateway's webhook and the
            // customer's return) could issue two receipts for one proforma.
            [$vat, $created] = InvoiceService::withNumberLock(function () use ($proforma) {
                $existing = Invoice::where('source_invoice_id', $proforma->id)->first();
                if ($existing) {
                    return [$existing, false];
                }

                return [DB::transaction(function () use ($proforma) {
                    $vat = Invoice::create([
                        'client_id' => $proforma->client_id,
                        ...$this->buyerFromProforma($proforma),
                        'invoice_num' => app(InvoiceService::class)->generateInvoiceNumber('vat'),
                        'date' => $this->clock->today(),
                        'due_date' => $this->clock->today(),
                        'date_paid' => now(),
                        'status' => InvoiceStatus::Paid->value,
                        'type' => 'vat',
                        'source_invoice_id' => $proforma->id,
                        'subtotal' => $proforma->subtotal,
                        'credit' => $proforma->credit,
                        'tax' => $proforma->tax,
                        'tax2' => $proforma->tax2,
                        'total' => $proforma->total,
                        'tax_rate' => $proforma->tax_rate,
                        'tax_rate2' => $proforma->tax_rate2,
                        'payment_method' => $proforma->payment_method,
                        'notes' => $this->withProformaReference($proforma),
                        // The same amounts at the same rate. Left out, the model
                        // stamped today's rate and bulletin on the VAT invoice, so
                        // a TRY customer's legal invoice showed a different lira
                        // amount from the proforma they had paid.
                        'source_currency' => $proforma->source_currency,
                        'billing_currency' => $proforma->billing_currency ?? $proforma->source_currency,
                        'exchange_rate' => $proforma->exchange_rate,
                        'exchange_rate_source' => $proforma->exchange_rate_source,
                        'exchange_rate_kind' => $proforma->exchange_rate_kind,
                        'exchange_rate_date' => $proforma->exchange_rate_date,
                        'exchange_rate_ref' => $proforma->exchange_rate_ref,
                        'tax_mode' => $proforma->tax_mode,
                        'language' => $proforma->language,
                    ]);

                    foreach ($proforma->items as $item) {
                        InvoiceItem::create([
                            'invoice_id' => $vat->id,
                            'client_id' => $proforma->client_id,
                            'type' => $item->type,
                            'rel_id' => $item->rel_id,
                            'description' => $item->description,
                            'qty' => $item->qty,
                            'amount' => $item->amount,
                            'taxed' => $item->taxed,
                            'tax_rate' => $item->tax_rate,
                            'tax_label' => $item->tax_label,
                            'unit' => $item->unit,
                            'due_date' => $item->due_date,
                        ]);
                    }

                    Log::info('Proforma #'.$proforma->id.' issued VAT invoice #'.$vat->id.' ('.$vat->invoice_num.')');

                    return $vat;
                }), true];
            });

            if (! $created) {
                return $vat;
            }

            // Notify the client (with the VAT invoice PDF) — outside the
            // transaction so listeners see committed state.
            event(new InvoiceCreated($vat));

            return $vat;
        } catch (\Throwable $e) {
            Log::error('Could not issue VAT invoice for proforma #'.$proforma->id.': '.$e->getMessage());

            return null;
        }
    }

    /**
     * The buyer the VAT invoice is issued to: the one frozen on the proforma,
     * because the document the money came from decides who was billed. Read
     * off the client record instead, a client who changed their details or
     * became exempt between the proforma and the payment got a VAT invoice
     * naming a different buyer from the one that paid.
     *
     * A column the proforma left empty is read from the client, as before:
     * the proforma itself shows the client's value for it (Invoice::buyer()),
     * and a proforma issued before a column joined the snapshot (tax office,
     * national ID, client type) has nothing to copy there.
     *
     * @return array<string,mixed>
     */
    private function buyerFromProforma(Invoice $proforma): array
    {
        $buyer = Invoice::buyerSnapshotFrom($proforma->client);

        foreach (array_keys($buyer) as $column) {
            $value = $proforma->getAttribute($column);
            if ($value !== null && $value !== '' && $value !== []) {
                $buyer[$column] = $value;
            }
        }

        return $buyer;
    }

    /**
     * The notes the VAT invoice carries: the proforma's own notes, with a line
     * naming the proforma it was issued for, so the two documents link in
     * plain text. Existing notes are kept; the reference is appended, never
     * overwriting them. The number is read straight off the proforma, never
     * rebuilt from numbering or id.
     */
    private function withProformaReference(Invoice $proforma): ?string
    {
        $reference = __('client.invoices.proforma_reference', [
            'number' => $proforma->invoice_num,
        ], $proforma->client?->language);

        $notes = trim((string) $proforma->notes);

        return $notes === '' ? $reference : $notes."\n".$reference;
    }
}
