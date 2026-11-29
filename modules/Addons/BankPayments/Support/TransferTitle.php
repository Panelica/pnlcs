<?php

namespace Modules\Addons\BankPayments\Support;

/**
 * Split a Polish transfer title into a clean reference and split-VAT metadata.
 *
 * Split payment titles look like:
 *   R2026/10/NR-157, Nr faktury: R2026/10/NR-157, Kwota VAT: 103,50, Identyfikator: 6482409327
 *
 * The whole tail is useful for audit, but not as a transaction reference.
 */
final class TransferTitle
{
    /**
     * @return array{reference: string|null, meta: array<string, mixed>}
     */
    public static function parse(?string $title): array
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', (string) $title));

        if ($raw === '') {
            return ['reference' => null, 'meta' => []];
        }

        $meta = [];
        $reference = $raw;

        if (preg_match('/\bNr faktury:\s*(.+?)(?=,\s*(?:Kwota VAT|Identyfikator)\b|$)/iu', $raw, $match)) {
            $invoice = trim($match[1]);

            if ($invoice !== '') {
                $reference = $invoice;
                $meta['invoice_number'] = $invoice;
                $meta['split_payment'] = true;
            }
        } else {
            $parts = preg_split('/,\s*(?:Nr faktury|Kwota VAT|Identyfikator):/iu', $raw);
            $reference = trim((string) ($parts[0] ?? $raw));
        }

        if (preg_match('/\bKwota VAT:\s*([0-9][0-9\s\x{00a0}.,]*)/iu', $raw, $match)) {
            $vat = self::amount($match[1]);

            if ($vat !== null) {
                $meta['vat_amount'] = $vat;
                $meta['split_payment'] = true;
            }
        }

        if (preg_match('/\bIdentyfikator:\s*([A-Za-z0-9-]+)/iu', $raw, $match)) {
            $meta['identifier'] = $match[1];
        }

        return [
            'reference' => $reference !== '' ? $reference : null,
            'meta' => $meta,
        ];
    }

    private static function amount(string $value): ?float
    {
        if (! preg_match('/([0-9]+(?:[.,][0-9]{1,2})?)/u', $value, $match)) {
            return null;
        }

        return round((float) str_replace(',', '.', $match[1]), 2);
    }
}
