<?php

namespace App\Services\WhmcsImport;

use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Imports the invoice history of a WHMCS installation: the invoices that are
 * finished with (paid, cancelled, refunded), each with its lines and the
 * payments recorded for it.
 *
 * It is a record of what happened elsewhere, and it is written as one:
 *
 *  - Rows are created directly, never through InvoiceService or
 *    PaymentService, so nothing is announced: no mail, no hook, no order
 *    accepted, no service renewed, no commission, no credit spent.
 *  - An imported invoice is of its own type and keeps the number WHMCS gave
 *    it. The number series of this installation is read per type, so the
 *    next invoice issued here continues where it was.
 *  - Its lines keep their text and money but point at nothing: a WHMCS
 *    "Hosting" line names a WHMCS service id, which is not a service here.
 *  - It is found again by its WHMCS id (invoices.import_ref), so a second run
 *    adds only what the first did not.
 *
 * An open invoice (unpaid, draft, collections, payment pending) is not
 * imported. Here it would be reminded, charged and suspended for, while
 * WHMCS still holds it, and the renewal it bills would be raised again by the
 * invoice run, which cannot see it in lines that point at nothing.
 */
class InvoiceImporter
{
    public const TYPE = 'imported';

    /** WHMCS statuses that are history, and what they are called here. */
    private const STATUSES = [
        'paid' => InvoiceStatus::Paid,
        'cancelled' => InvoiceStatus::Cancelled,
        'refunded' => InvoiceStatus::Refunded,
    ];

    private const MONEY = ['subtotal', 'credit', 'tax', 'tax2', 'total', 'tax_rate', 'tax_rate2'];

    public function __construct(protected MappingEngine $engine) {}

    /**
     * @param  callable(callable(array<string, mixed>): void): void  $rows  yields each invoice row, already carrying `client_email`, `client_currency`, `items` and `payments`
     * @param  array<string, mixed>  $mapping  ['columns' => ..., 'constants' => ...]
     * @return array{total: int, added: int, updated: int, skipped: int, errors: int, error_details: list<array<string, mixed>>, skipped_details: list<array<string, mixed>>}
     */
    public function run(callable $rows, array $mapping): array
    {
        $summary = ['total' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'error_details' => [], 'skipped_details' => []];

        $rows(function (array $row) use ($mapping, &$summary) {
            $summary['total']++;

            $whmcsId = (int) ($row['id'] ?? 0);
            if ($whmcsId <= 0) {
                $summary['errors']++;
                $summary['error_details'][] = $this->detail($row, __('whmcs_import.validation.missing', ['field' => 'id']));

                return;
            }

            $target = $this->engine->apply($row, $mapping);
            $status = self::STATUSES[strtolower(trim((string) ($target['status'] ?? '')))] ?? null;
            if ($status === null) {
                $summary['skipped']++;
                $summary['skipped_details'][] = $this->detail($row, __('whmcs_import.log.skip_open_invoice', ['status' => (string) ($target['status'] ?? '-')]));

                return;
            }

            $ref = 'whmcs:'.$whmcsId;
            if (Invoice::where('import_ref', $ref)->exists()) {
                $summary['skipped']++;
                $summary['skipped_details'][] = $this->detail($row, __('whmcs_import.log.skip_exists'));

                return;
            }

            $email = trim((string) ($row['client_email'] ?? ''));
            $client = $email !== '' ? Client::where('email', $email)->first() : null;
            if ($client === null) {
                $summary['errors']++;
                $summary['error_details'][] = $this->detail($row, __('whmcs_import.validation.client_not_found', ['email' => $email ?: '-']));

                return;
            }

            $date = $this->date($target['date'] ?? null);
            if ($date === null) {
                $summary['errors']++;
                $summary['error_details'][] = $this->detail($row, __('whmcs_import.validation.missing', ['field' => 'date']));

                return;
            }

            try {
                DB::transaction(fn () => $this->persist($client, $row, $target, $status, $ref, $date));
            } catch (\Throwable $e) {
                $summary['errors']++;
                $summary['error_details'][] = $this->detail($row, $e->getMessage());

                return;
            }

            $summary['added']++;
        });

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $target
     */
    protected function persist(Client $client, array $row, array $target, InvoiceStatus $status, string $ref, string $date): Invoice
    {
        // The amounts are in the currency the WHMCS client was billed in, and
        // they are final: no rate of today is stamped over them.
        $currency = strtoupper(trim((string) ($row['client_currency'] ?? ''))) ?: strtoupper((string) Currency::getDefault()?->code);

        $attributes = [
            'client_id' => $client->id,
            ...Invoice::buyerSnapshotFrom($client),
            'import_ref' => $ref,
            'type' => self::TYPE,
            // WHMCS numbers an invoice by its id unless a custom number was set.
            'invoice_num' => trim((string) ($target['invoice_num'] ?? '')) ?: (string) $row['id'],
            'date' => $date,
            'due_date' => $this->date($target['due_date'] ?? null) ?? $date,
            'date_paid' => $status === InvoiceStatus::Paid ? $this->date($target['date_paid'] ?? null, true) : null,
            'status' => $status->value,
            'payment_method' => ($target['payment_method'] ?? null) ?: null,
            'notes' => ($target['notes'] ?? null) ?: null,
            'tax_mode' => null,
        ];
        foreach (self::MONEY as $field) {
            $attributes[$field] = is_numeric($target[$field] ?? null) ? (float) $target[$field] : 0;
        }
        if ($currency !== '') {
            $attributes += ['source_currency' => $currency, 'billing_currency' => $currency, 'exchange_rate' => 1];
        }

        $invoice = new Invoice;
        $invoice->forceFill($attributes)->save();

        foreach (($row['items'] ?? []) as $item) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'client_id' => $client->id,
                'type' => 'Item',
                'rel_id' => 0,
                'description' => (string) ($item['description'] ?? ''),
                'qty' => 1,
                'amount' => is_numeric($item['amount'] ?? null) ? (float) $item['amount'] : 0,
                'taxed' => (bool) (int) ($item['taxed'] ?? 0),
            ]);
        }

        foreach (($row['payments'] ?? []) as $payment) {
            Transaction::create([
                'client_id' => $client->id,
                'invoice_id' => $invoice->id,
                'gateway' => (string) ($payment['gateway'] ?? '') ?: 'imported',
                'date' => $this->date($payment['date'] ?? null) ?? $date,
                'description' => (string) ($payment['description'] ?? ''),
                'amount_in' => is_numeric($payment['amountin'] ?? null) ? (float) $payment['amountin'] : 0,
                'fees' => is_numeric($payment['fees'] ?? null) ? (float) $payment['fees'] : 0,
                'amount_out' => is_numeric($payment['amountout'] ?? null) ? (float) $payment['amountout'] : 0,
                'rate' => is_numeric($payment['rate'] ?? null) ? (float) $payment['rate'] : 1,
                'transaction_id' => ($payment['transid'] ?? null) ?: null,
            ]);
        }

        return $invoice;
    }

    /** A WHMCS date, or null for an empty or zero one ("0000-00-00"). */
    protected function date(mixed $value, bool $withTime = false): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00') || str_starts_with($value, '-0001-')) {
            return null;
        }

        try {
            $parsed = Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }

        return $withTime ? $parsed->toDateTimeString() : $parsed->toDateString();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function detail(array $row, string $message): array
    {
        return [
            'whmcs_id' => $row['id'] ?? null,
            'domain' => $row['invoicenum'] ?? null,
            'email' => $row['client_email'] ?? null,
            'error' => $message,
        ];
    }
}
