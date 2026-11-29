<?php

namespace Modules\Addons\BankPayments\Services\Csv;

use DateTimeImmutable;
use Modules\Addons\BankPayments\Support\TransferTitle;

/**
 * Reads the operation-history CSV exported by Nest Bank.
 *
 * The file starts with account metadata, then a CSV table:
 * Data księgowania, Data operacji, Rodzaj operacji, Kwota, Waluta,
 * Dane kontrahenta, Numer rachunku kontrahenta, Tytuł operacji, Saldo po operacji.
 */
class NestBankCsvParser implements BankCsvParser
{
    public function parse(string $contents, string $filename): array
    {
        $contents = $this->decode($contents);
        $lines = preg_split('/\R/u', $contents) ?: [];
        $recipientAccount = null;
        $header = null;
        $rows = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (preg_match('/^Numer rachunku:\s*(.+)$/iu', $line, $match)) {
                $recipientAccount = $this->account($match[1]);
                continue;
            }

            if ($header === null) {
                $candidate = str_getcsv($line, ',', '"', '\\');
                $normalized = array_map(fn ($value): string => $this->normalizeHeader((string) $value), $candidate);

                if (in_array('data_ksiegowania', $normalized, true)
                    && in_array('tytul_operacji', $normalized, true)) {
                    $header = $normalized;
                }

                continue;
            }

            $values = str_getcsv($line, ',', '"', '\\');
            if (count($values) < count($header)) {
                continue;
            }

            $row = array_combine($header, array_slice($values, 0, count($header)));
            if ($row === false || trim((string) ($row['data_ksiegowania'] ?? '')) === '') {
                continue;
            }

            $amount = $this->amount($row['kwota'] ?? null);
            if ($amount === null || $amount <= 0) {
                continue;
            }

            $operationDate = $this->date($row['data_ksiegowania'] ?? null)
                ?? $this->date($row['data_operacji'] ?? null);
            $sender = $this->sender($row['dane_kontrahenta'] ?? null);
            $currency = strtoupper(trim((string) ($row['waluta'] ?? 'PLN'))) ?: 'PLN';
            $title = TransferTitle::parse($this->clean($row['tytul_operacji'] ?? null));

            $rows[] = [
                'amount' => $amount,
                'currency' => substr($currency, 0, 3),
                'transaction_date' => $operationDate,
                'sender_name' => $sender,
                'sender_account' => $this->account($row['numer_rachunku_kontrahenta'] ?? null),
                'recipient_account' => $recipientAccount,
                'reference' => $title['reference'],
                'raw_payload' => array_merge([
                    'parser' => 'nest_bank_csv',
                    'format' => 'csv',
                    'source_file' => $filename,
                    'operation_type' => $this->clean($row['rodzaj_operacji'] ?? null),
                    'balance_after' => $this->clean($row['saldo_po_operacji'] ?? null),
                ], $title['meta']),
            ];
        }

        return $rows;
    }

    private function decode(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            return substr($contents, 3);
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            return mb_convert_encoding($contents, 'UTF-8', 'Windows-1250');
        }

        return $contents;
    }

    private function normalizeHeader(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(['ą', 'ć', 'ę', 'ł', 'ń', 'ó', 'ś', 'ź', 'ż'], ['a', 'c', 'e', 'l', 'n', 'o', 's', 'z', 'z'], $value);
        $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? '';

        return trim($value, '_');
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function sender(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return $this->clean(explode('|', $value, 2)[0]);
    }

    private function amount(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $number = preg_replace('/[\s\x{00a0}]/u', '', $value) ?? '';
        $number = str_replace(',', '.', $number);
        $number = preg_replace('/[^0-9.\-]/', '', $number) ?? '';

        return is_numeric($number) ? round((float) $number, 2) : null;
    }

    private function date(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['!d-m-Y', '!d.m.Y', '!d/m/Y', '!Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if ($date !== false && (! is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function account(?string $value): ?string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? '';

        return $normalized !== '' ? strtoupper($normalized) : null;
    }
}
