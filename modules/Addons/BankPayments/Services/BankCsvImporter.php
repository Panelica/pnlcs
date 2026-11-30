<?php

namespace Modules\Addons\BankPayments\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Models\BankTransaction;
use Modules\Addons\BankPayments\Services\Statements\BankStatementParser;
use Throwable;

class BankCsvImporter
{
    public function __construct(private readonly InvoiceMatcher $matcher) {}

    /**
     * @return array{imported: int, verified: int, duplicates: int, errors: int, skipped: int}
     */
    public function import(UploadedFile $file, string $bank, bool $verifyOnly = false): array
    {
        $contents = file_get_contents($file->getRealPath());

        if ($contents === false) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_bad_file'));
        }

        $format = $this->format($file, $contents);
        $class = $bank === 'standard'
            ? config("bank-payments.standard_parsers.{$format}")
            : config("bank-payments.{$format}_parsers.".$bank);

        if (! is_string($class) || ! class_exists($class)) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_unknown_parser'));
        }

        // A Standard (auto) statement names no bank, while the transfers read
        // from the bank's e-mails carry the mailbox's bank. Confirming against
        // the e-mails therefore looks across every bank for a standard file.
        $emailActive = BankMailbox::query()
            ->when($bank !== 'standard', fn ($query) => $query->where('bank', $bank))
            ->where('active', true)
            ->exists();

        if ($verifyOnly && ! $emailActive) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_verify_requires_mailbox'));
        }

        /** @var BankStatementParser $parser */
        $parser = app($class);
        $rows = $parser->parse($contents, $file->getClientOriginalName());
        $imported = 0;
        $verified = 0;
        $duplicates = 0;
        $errors = 0;
        $skipped = 0;
        $existingCounts = [];
        $seenCounts = [];

        foreach ($rows as $row) {
            try {
                $amount = round((float) ($row['amount'] ?? 0), 2);
                $currency = strtoupper((string) ($row['currency'] ?? 'PLN'));
                $date = $row['transaction_date'] ?? null;
                $reference = $row['reference'] ?? null;

                if ($amount <= 0 || $date === null) {
                    $skipped++;
                    continue;
                }

                /*
                 * Identical rows are legitimate: a customer can pay the same
                 * invoice twice on the same day with the same title. Count the
                 * matching rows already stored and the occurrences in this
                 * statement; a row is a duplicate only when the stored rows
                 * already cover its position in the file.
                 */
                $key = implode('|', [
                    $bank,
                    (string) $date,
                    number_format($amount, 2, '.', ''),
                    $currency,
                    (string) $reference,
                ]);
                $seen = $seenCounts[$key] ?? 0;
                $seenCounts[$key] = $seen + 1;
                $existingCounts[$key] ??= $this->matchingTransactions(
                    $bank, $date, $amount, $currency, $reference
                )->count();

                $duplicate = null;
                if ($existingCounts[$key] > $seen) {
                    $duplicate = $this->matchingTransactions($bank, $date, $amount, $currency, $reference)
                        ->latest('id')
                        ->first();
                }

                if ($duplicate) {
                    if ($emailActive && $duplicate->verified_at === null) {
                        $duplicate->update([
                            'verified_at' => now(),
                            'verification_source' => $format,
                            'verification_file' => $file->getClientOriginalName(),
                        ]);
                        $verified++;
                    } else {
                        $duplicates++;
                    }

                    continue;
                }

                if ($verifyOnly) {
                    $skipped++;
                    continue;
                }

                $fingerprint = hash('sha256', implode('|', [
                    $date,
                    number_format($amount, 2, '.', ''),
                    $currency,
                    (string) ($row['sender_account'] ?? ''),
                    (string) $reference,
                ]));

                $transaction = BankTransaction::create([
                    'bank_message_id' => null,
                    'source' => $format,
                    'import_file' => $file->getClientOriginalName(),
                    'verified_at' => now(),
                    'verification_source' => $format,
                    'verification_file' => $file->getClientOriginalName(),
                    'bank' => $bank,
                    'operation_type' => data_get($row, 'raw_payload.operation_type'),
                    'transaction_date' => $date,
                    'amount' => $amount,
                    'currency' => $currency,
                    'sender_name' => $row['sender_name'] ?? null,
                    'sender_account' => $row['sender_account'] ?? null,
                    'recipient_account' => $row['recipient_account'] ?? null,
                    'reference' => $reference,
                    'raw_payload' => $row['raw_payload'] ?? null,
                    'fingerprint' => $fingerprint,
                ]);

                $this->matcher->match($transaction);
                $imported++;
            } catch (Throwable $e) {
                $errors++;
                Log::warning('BankPayments: CSV row import failed', [
                    'bank' => $bank,
                    'file' => $file->getClientOriginalName(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return compact('imported', 'verified', 'duplicates', 'errors', 'skipped');
    }

    /**
     * Transfers already known for this statement row. A named bank also sees
     * rows an earlier Standard (auto) import stored, and a standard file sees
     * every bank's rows, so neither path books one transfer twice.
     */
    private function matchingTransactions(string $bank, mixed $date, float $amount, string $currency, ?string $reference)
    {
        return BankTransaction::query()
            ->when(
                $bank !== 'standard',
                fn ($query) => $query->whereIn('bank', [$bank, 'standard'])
            )
            ->whereDate('transaction_date', $date)
            ->where('amount', $amount)
            ->where('currency', $currency)
            ->when(
                $reference === null || $reference === '',
                fn ($query) => $query->where(fn ($inner) => $inner->whereNull('reference')->orWhere('reference', '')),
                fn ($query) => $query->where('reference', $reference)
            );
    }

    private function format(UploadedFile $file, string $contents): string
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (str_contains($contents, 'BkToCstmrStmt')
            || str_contains($contents, 'camt.053')) {
            return 'camt053';
        }

        if (preg_match('/^\s*:20:/m', $contents)
            || in_array($extension, ['mt940', 'sta', '940'], true)) {
            return 'mt940';
        }

        return 'csv';
    }

}
