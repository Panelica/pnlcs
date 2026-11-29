<?php

namespace Modules\Addons\BankPayments\Services\Statements;

use DateTimeImmutable;
use Modules\Addons\BankPayments\Support\TransferTitle;

/**
 * Parses a SWIFT MT940 statement into incoming transactions.
 *
 * Only credit entries (:61: with C) become bank transactions; debit entries
 * are deliberately ignored. The :86: field is bank-specific, so its numbered
 * subfields are collected generically and the Nest Bank profile reads the
 * title/sender/account fields it uses.
 */
class Mt940Parser implements BankStatementParser
{
    public function parse(string $contents, string $filename): array
    {
        $blocks = $this->blocks($this->decode($contents));
        $transactions = [];
        $recipientAccount = null;
        $currency = 'PLN';
        $statementRef = null;
        $pending = null;

        foreach ($blocks as $block) {
            $value = trim((string) $block['value']);

            switch ($block['tag']) {
                case '20':
                    if ($pending !== null) {
                        $transactions[] = $pending;
                        $pending = null;
                    }
                    $statementRef = $value !== '' ? $value : null;
                    break;

                case '25':
                    $recipientAccount = $this->account($value);
                    break;

                case '60F':
                case '62F':
                    $currency = $this->balanceCurrency($value) ?: $currency;
                    break;

                case '61':
                    if ($pending !== null) {
                        $transactions[] = $pending;
                        $pending = null;
                    }

                    $pending = $this->entry($value, $currency, $recipientAccount, $statementRef, $filename);
                    break;

                case '86':
                    if ($pending !== null) {
                        $pending = $this->withDetails($pending, $value);
                        $transactions[] = $pending;
                        $pending = null;
                    }
                    break;
            }
        }

        if ($pending !== null) {
            $transactions[] = $pending;
        }

        return array_values(array_filter($transactions, fn (array $transaction): bool => ($transaction['amount'] ?? 0) > 0 && ! empty($transaction['transaction_date'])));
    }

    /**
     * @return array<int, array{tag: string, value: string}>
     */
    private function blocks(string $contents): array
    {
        $blocks = [];
        $current = null;

        foreach (preg_split('/\R/u', $contents) ?: [] as $line) {
            $line = rtrim($line, "\r");

            if (preg_match('/^:([0-9]{2}[A-Z]?):(.*)$/u', $line, $match)) {
                if ($current !== null) {
                    $blocks[] = $current;
                }

                $current = ['tag' => $match[1], 'value' => $match[2]];
                continue;
            }

            if ($current !== null) {
                $current['value'] .= "\n".$line;
            }
        }

        if ($current !== null) {
            $blocks[] = $current;
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entry(string $value, string $currency, ?string $recipientAccount, ?string $statementRef, string $filename): ?array
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if (! preg_match('/^(\d{6})(\d{4})?([CD])([A-Z]?)([0-9][0-9.,]*)([A-Z0-9]{4})(.*)$/u', $value, $match)) {
            return null;
        }

        if ($match[3] !== 'C') {
            return null;
        }

        $amount = $this->amount($match[5]);
        $date = $this->date($match[1]);

        if ($amount === null || $amount <= 0 || $date === null) {
            return null;
        }

        $entryRef = trim($match[7], " /");
        if ($entryRef === '' || $entryRef === 'NONREF') {
            $entryRef = null;
        }

        return [
            'amount' => $amount,
            'currency' => $currency,
            'transaction_date' => $date,
            'sender_name' => null,
            'sender_account' => null,
            'recipient_account' => $recipientAccount,
            'reference' => null,
            'raw_payload' => [
                'parser' => 'mt940',
                'format' => 'mt940',
                'source_file' => $filename,
                'statement' => $statementRef,
                'entry_reference' => $entryRef,
                'transaction_type' => $match[6],
                'mt940_raw' => $value,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @return array<string, mixed>
     */
    private function withDetails(array $transaction, string $details): array
    {
        $fields = $this->fields($details);
        $reference = $this->fieldsValue($fields, [20, 21, 22, 23]) ?: (string) ($transaction['raw_payload']['entry_reference'] ?? '');
        $title = TransferTitle::parse($reference);
        $sender = $this->fieldsValue($fields, [27, 28]);
        $account = $this->firstFieldsValue($fields, [38, 32, 31]);

        $transaction['sender_name'] = $sender !== '' ? $sender : null;
        $transaction['sender_account'] = $account !== '' ? $this->account($account) : null;
        $transaction['reference'] = $title['reference'];
        $transaction['raw_payload'] = array_merge($transaction['raw_payload'], [
            'operation_type' => $this->fieldsValue($fields, [0]) ?: null,
            'mt940_fields' => $fields,
        ], $title['meta']);

        return $transaction;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function fields(string $details): array
    {
        $fields = [];
        $details = str_replace(["\r\n", "\r"], "\n", $details);

        if (preg_match_all('/<([0-9]{2})(.*?)(?=<[0-9]{2}|$)/s', $details, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $number = (int) $match[1];
                $value = trim((string) preg_replace('/\s+/u', ' ', $match[2]));
                $fields[$number][] = $value;
            }
        }

        return $fields;
    }

    /**
     * @param  array<int, array<int, string>>  $fields
     * @param  array<int, int>  $numbers
     */
    private function fieldsValue(array $fields, array $numbers): string
    {
        $parts = [];

        foreach ($numbers as $number) {
            foreach ($fields[$number] ?? [] as $value) {
                if ($value !== '') {
                    $parts[] = $value;
                }
            }
        }

        return trim(implode('', $parts));
    }

    /**
     * @param  array<int, array<int, string>>  $fields
     * @param  array<int, int>  $numbers
     */
    private function firstFieldsValue(array $fields, array $numbers): string
    {
        foreach ($numbers as $number) {
            $value = $this->fieldsValue($fields, [$number]);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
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

    private function amount(string $value): ?float
    {
        $number = str_replace(',', '.', trim($value));

        return is_numeric($number) ? round((float) $number, 2) : null;
    }

    private function date(string $value): ?string
    {
        if (! preg_match('/^\d{6}$/', $value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!ymd', $value);

        return $date ? $date->format('Y-m-d') : null;
    }

    private function balanceCurrency(string $value): ?string
    {
        return preg_match('/[A-Z]{3}/', strtoupper($value), $match) ? $match[0] : null;
    }

    private function account(?string $value): ?string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? '';

        return $normalized !== '' ? strtoupper($normalized) : null;
    }
}
