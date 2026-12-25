<?php

namespace Modules\Ksef\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Reads the business fields and line items (FaWiersz) out of an imported
 * KSeF invoice XML so the admin screen can show it as a document instead of
 * only raw XML.
 */
final class ImportedInvoiceXml
{
    /**
     * @return array{
     *     currency: ?string,
     *     items: list<array{
     *         line_no: ?string, name: ?string, unit: ?string, quantity: ?float,
     *         unit_price: ?float, discount: ?float, net: ?float, vat_rate: ?string,
     *         vat: ?float, gross: ?float, gtu: ?string, pkwiu: ?string, cn: ?string, pkob: ?string, index: ?string
     *     }>,
     *     totals: array{net: float, vat: float, gross: float}
     * }
     */
    public static function parse(?string $xml): array
    {
        $empty = [
            'currency' => null,
            'items' => [],
            'totals' => ['net' => 0.0, 'vat' => 0.0, 'gross' => 0.0],
        ];

        if (! is_string($xml) || trim($xml) === '') {
            return $empty;
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return $empty;
        }

        $xpath = new DOMXPath($document);

        $text = static function (string $query, ?\DOMNode $context = null) use ($xpath): ?string {
            $nodes = $context === null ? $xpath->query($query) : $xpath->query($query, $context);
            $node = $nodes ? $nodes->item(0) : null;
            if (! $node) {
                return null;
            }

            $value = trim((string) $node->textContent);

            return $value === '' ? null : $value;
        };

        $number = static function (?string $value): ?float {
            if ($value === null) {
                return null;
            }

            $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $value);

            return is_numeric($value) ? (float) $value : null;
        };

        $currency = $text('//*[local-name()="Fa"]/*[local-name()="KodWaluty"]')
            ?? $text('//*[local-name()="KodWaluty"]');

        $items = [];
        $itemTotals = ['net' => 0.0, 'vat' => 0.0, 'gross' => 0.0];

        foreach ($xpath->query('//*[local-name()="FaWiersz"]') ?: [] as $row) {
            if (! $row instanceof DOMElement) {
                continue;
            }

            $field = static fn (string $name): ?string => $text('./*[local-name()="'.$name.'"]', $row);

            $quantity = $number($field('P_8B'));
            $rate = $field('P_12');
            $rateValue = $rate !== null && is_numeric(str_replace(',', '.', $rate))
                ? (float) str_replace(',', '.', $rate)
                : null;

            // FA(2) writes the line net as P_11 (VAT as P_11Vat) and the net
            // unit price as P_9A. FA(3) can instead carry the gross unit
            // price in P_9B and the line gross in P_11A (advance invoices
            // and other FA(3) variants), leaving the net to be derived.
            $lineNet = $number($field('P_11'));
            $lineGross = $number($field('P_11A'));
            $lineVat = $number($field('P_11Vat'));
            $priceNet = $number($field('P_9A'));
            $priceGross = $number($field('P_9B'));
            $divisor = $rateValue !== null ? 1 + $rateValue / 100 : 1.0;

            $net = $lineNet;
            $gross = $lineGross;
            $unitPrice = $priceNet;

            if ($net === null && $gross !== null) {
                $net = round($gross / $divisor, 2);
                if ($unitPrice === null) {
                    $unitPrice = $priceGross !== null
                        ? round($priceGross / $divisor, 2)
                        : ($quantity !== null && $quantity != 0.0 ? round($net / $quantity, 2) : null);
                }
            } elseif ($net === null && $priceGross !== null && $quantity !== null) {
                $gross = round($quantity * $priceGross, 2);
                $net = round($gross / $divisor, 2);
                $unitPrice = round($priceGross / $divisor, 2);
            } elseif ($net === null && $priceNet !== null && $quantity !== null) {
                $net = round($quantity * $priceNet, 2);
            } elseif ($unitPrice === null && $priceGross !== null) {
                $unitPrice = round($priceGross / $divisor, 2);
            }

            $vat = $lineVat;
            if ($vat === null && $net !== null) {
                if ($rateValue !== null) {
                    $vat = round($net * $rateValue / 100, 2);
                } elseif ($rate !== null && in_array(strtoupper($rate), ['ZW', 'OO', 'NP', '0'], true)) {
                    $vat = 0.0;
                }
            }

            if ($gross === null && $net !== null && $vat !== null) {
                $gross = round($net + $vat, 2);
            }

            $items[] = [
                'line_no' => $field('NrWierszaFa'),
                'name' => $field('P_7'),
                'unit' => $field('P_8A'),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount' => $number($field('P_10')),
                'net' => $net,
                'vat_rate' => $rate,
                'vat' => $vat,
                'gross' => $gross,
                'gtu' => $field('GTU'),
                'pkwiu' => $field('PKWiU'),
                'cn' => $field('CN'),
                'pkob' => $field('PKOB'),
                'index' => $field('Indeks'),
            ];

            $itemTotals['net'] += (float) $net;
            $itemTotals['vat'] += (float) $vat;
            $itemTotals['gross'] += (float) $gross;
        }

        // Prefer the invoice-level totals from the XML (FA(2) and FA(3) sum
        // VAT groups under P_13_* and P_14_*); fall back to item sums.
        $xmlNet = 0.0;
        $xmlVat = 0.0;
        $hasXmlNet = false;
        $hasXmlVat = false;
        foreach ($xpath->query('//*[local-name()="Fa"]/*[starts-with(local-name(), "P_13_")]') ?: [] as $node) {
            $value = $number(trim((string) $node->textContent));
            if ($value !== null) {
                $xmlNet += $value;
                $hasXmlNet = true;
            }
        }
        foreach ($xpath->query('//*[local-name()="Fa"]/*[starts-with(local-name(), "P_14_")]') ?: [] as $node) {
            $value = $number(trim((string) $node->textContent));
            if ($value !== null) {
                $xmlVat += $value;
                $hasXmlVat = true;
            }
        }
        $xmlGross = $number($text('//*[local-name()="Fa"]/*[local-name()="P_15"]'));
        $itemNet = round($itemTotals['net'], 2);
        $itemVat = round($itemTotals['vat'], 2);
        $itemGross = round($itemTotals['gross'], 2);

        $net = $hasXmlNet && ! ($xmlNet == 0.0 && $itemNet > 0.0) ? $xmlNet : ($itemNet != 0.0 || ! $hasXmlNet ? $itemNet : $xmlNet);
        $vat = $hasXmlVat && ! ($xmlVat == 0.0 && $itemVat > 0.0) ? $xmlVat : ($itemVat != 0.0 || ! $hasXmlVat ? $itemVat : $xmlVat);
        $computedGross = $hasXmlNet || $hasXmlVat ? round($xmlNet + $xmlVat, 2) : 0.0;
        $fallbackGross = $xmlGross === null || ($xmlGross == 0.0 && ($itemGross > 0.0 || $computedGross > 0.0))
            ? ($itemGross > 0.0 ? $itemGross : $computedGross)
            : $xmlGross;

        $totals = [
            'net' => round($net, 2),
            'vat' => round($vat, 2),
            'gross' => round($fallbackGross, 2),
        ];

        return [
            'currency' => $currency,
            'items' => $items,
            'totals' => $totals,
        ];
    }
}
