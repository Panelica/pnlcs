<?php

namespace Modules\Addons\BankPayments\Services\Statements;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Addons\BankPayments\Support\TransferTitle;

/**
 * Best-effort standard CSV statement parser.
 *
 * CSV has no ISO schema; this parser auto-detects common delimiters, encoding
 * and Polish/English column names. Bank-specific exports can still use a
 * dedicated parser.
 */
class CsvStandardParser implements BankStatementParser
{
    private const ALIASES = [
        'date' => ['data_ksiegowania', 'data_operacji', 'data', 'date', 'booking_date', 'value_date'],
        'amount' => ['kwota', 'amount', 'kwota_operacji', 'wartosc', 'value'],
        'currency' => ['waluta', 'currency', 'ccy'],
        'sender' => ['dane_kontrahenta', 'nadawca', 'sender', 'kontrahent', 'payer'],
        'sender_account' => ['numer_rachunku_kontrahenta', 'rachunek_nadawcy', 'sender_account', 'payer_account'],
        'reference' => ['tytul_operacji', 'tytul', 'opis', 'reference', 'description', 'title'],
        'recipient_account' => ['rachunek_odbiorcy', 'recipient_account', 'account'],
    ];

    public function parse(string $contents, string $filename): array
    {
        $contents = $this->decode($contents);
        $lines = preg_split('/\R/u', $contents) ?: [];
        $header = null;
        $delimiter = ',';
        $recipientAccount = null;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (preg_match('/^Numer rachunku:\s*(.+)$/iu', $line, $match)) {
                $recipientAccount = $this->account($match[1]);
                continue;
            }

            $candidateDelimiter = $this->delimiter($line);
            $candidate = str_getcsv($line, $candidateDelimiter, '"', '\\');
            $normalized = array_map(fn ($value): string => $this->normalize((string) $value), $candidate);

            if ($this->matchHeader($normalized) !== null) {
                $header = $normalized;
                $delimiter = $candidateDelimiter;
                break;
            }
        }

        if ($header === null) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_bad_file'));
        }

        $map = $this->matchHeader($header);
        $rows = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || $this->normalizeHeaderLine($line) === $this->normalizeHeaderLine(implode($delimiter, $header))) {
                continue;
            }

            $values = str_getcsv($line, $delimiter, '"', '\\');
            if (count($values) < count($header)) {
                continue;
            }

            $row = array_combine($header, array_slice($values, 0, count($header)));
            if ($row === false) {
                continue;
            }

            $amount = $this->amount($row[$map['amount']] ?? null);
            $date = $this->date($row[$map['date']] ?? null);

            if ($amount === null || $amount <= 0 || $date === null) {
                continue;
            }

            $field = fn (string $name): ?string => isset($map[$name]) ? ($row[$map[$name]] ?? null) : null;
            $title = TransferTitle::parse($this->clean($field('reference')));
            $sender = $this->clean($field('sender'));

            $rows[] = [
                'amount' => $amount,
                'currency' => strtoupper(trim((string) ($field('currency') ?? 'PLN'))) ?: 'PLN',
                'transaction_date' => $date,
                'sender_name' => $sender !== null ? trim(explode('|', $sender, 2)[0]) : null,
                'sender_account' => $this->account($field('sender_account')),
                'recipient_account' => $this->account($field('recipient_account')) ?: $recipientAccount,
                'reference' => $title['reference'],
                'raw_payload' => array_merge([
                    'parser' => 'standard_csv',
                    'format' => 'csv',
                    'source_file' => $filename,
                ], $title['meta']),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, string>|null
     */
    private function matchHeader(array $headers): ?array
    {
        $map = [];

        foreach (self::ALIASES as $field => $aliases) {
            foreach ($headers as $index => $header) {
                if (in_array($header, $aliases, true)) {
                    $map[$field] = $header;
                    break;
                }
            }
        }

        return isset($map['date'], $map['amount']) ? $map : null;
    }

    private function delimiter(string $line): string
    {
        $counts = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];

        arsort($counts);

        return (string) array_key_first($counts);
    }

    private function normalizeHeaderLine(string $line): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($line));
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(['ą', 'ć', 'ę', 'ł', 'ń', 'ó', 'ś', 'ź', 'ż'], ['a', 'c', 'e', 'l', 'n', 'o', 's', 'z', 'z'], $value);
        $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? '';

        return trim($value, '_');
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

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function account(?string $value): ?string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? '';

        return $normalized !== '' ? strtoupper($normalized) : null;
    }
}
