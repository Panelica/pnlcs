<?php

namespace Modules\Ksef\Support;

use App\Models\Invoice;
use App\Models\Setting;

/**
 * Builds the invoice XML for KSeF 2.0.
 *
 * Follows the FA(3) structure (schema 1-0E, targetNamespace
 * http://crd.gov.pl/wzor/2025/06/25/13775/), mandatory in production since
 * 1 February 2026; FA(2) is no longer accepted there.
 */
class InvoiceXmlBuilder
{
    private const NS = 'http://crd.gov.pl/wzor/2025/06/25/13775/';

    /**
     * @return string FA(3) XML document
     */
    public function build(Invoice $invoice, string $sellerNip): string
    {
        $invoice = $invoice->load('items');

        $sellerName = $this->sellerName($invoice);
        $currency = $this->currency($invoice);

        $lines = '';
        $totals = $this->totals($invoice, $lines);
        $issueDate = ($invoice->date ?? now())->format('Y-m-d');

        $buyerNip = $invoice->buyer('tax_id');

        if (Nip::isValid($buyerNip)) {
            $buyerNip = Nip::normalize($buyerNip);
        } else {
            $buyerNip = null;
        }

        // The seller's NIP is not taken from the invoice: it is the number the
        // KSeF session authenticates with (KsefClient::authenticate signs the
        // AuthTokenRequest with it). A general-settings tax id written in any
        // other form - with the PL prefix, with dashes, or simply a different
        // number - would make the document identify a taxpayer the session is
        // not, and the operator would see only a rejection. The rest of the
        // seller block below is the frozen one.

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Faktura xmlns="'.self::NS.'" xmlns:etd="http://crd.gov.pl/xml/schematy/dziedzinowe/mf/2022/01/05/eD/DefinicjeTypy/">'
            .$this->naglowek()
            .$this->podmiot1($sellerNip, $sellerName, $invoice)
            .$this->podmiot2($invoice, $buyerNip)
            .'<Fa>'
            .'<KodWaluty>'.e($currency).'</KodWaluty>'
            .'<P_1>'.$issueDate.'</P_1>'
            .'<P_2>'.e((string) ($invoice->invoice_num ?? $invoice->id)).'</P_2>'
            .$totals
            .$this->adnotacje()
            .'<RodzajFaktury>VAT</RodzajFaktury>'
            .$lines
            .$this->platnosc($invoice)
            .'</Fa>'
            .'</Faktura>';
    }

    private function naglowek(): string
    {
        return '<Naglowek>'
            .'<KodFormularza kodSystemowy="FA (3)" wersjaSchemy="1-0E">FA</KodFormularza>'
            .'<WariantFormularza>3</WariantFormularza>'
            .'<DataWytworzeniaFa>'.gmdate('Y-m-d\TH:i:s\Z').'</DataWytworzeniaFa>'
            .'<SystemInfo>PNLCS</SystemInfo>'
            .'</Naglowek>';
    }

    private function podmiot1(string $nip, string $name, Invoice $invoice): string
    {
        $nip = Nip::normalize($nip);

        return '<Podmiot1>'
            .'<DaneIdentyfikacyjne>'
            .'<NIP>'.e($nip).'</NIP>'
            .'<Nazwa>'.e($name).'</Nazwa>'
            .'</DaneIdentyfikacyjne>'
            .'<Adres><KodKraju>PL</KodKraju><AdresL1>'.e($this->sellerAddress($invoice)).'</AdresL1></Adres>'
            .'</Podmiot1>';
    }

    private function podmiot2(Invoice $invoice, ?string $nip): string
    {
        $id = $nip
            ? '<NIP>'.e($nip).'</NIP>'
            : '<BrakID>1</BrakID>';

        $name = trim((string) ($invoice->buyer('company_name') ?: $invoice->buyer('first_name').' '.$invoice->buyer('last_name')));

        $address = '';
        $country = (string) ($invoice->buyer('country') ?: 'PL');
        $parts = array_filter([
            trim((string) ($invoice->buyer('address1') ?: '')),
            trim((string) ($invoice->buyer('postcode') ?: '')),
            trim((string) ($invoice->buyer('city') ?: '')),
        ]);
        $line = implode(' ', $parts);
        if ($line !== '') {
            $address = '<Adres><KodKraju>'.e($country).'</KodKraju><AdresL1>'.e($line).'</AdresL1></Adres>';
        }

        return '<Podmiot2>'
            .'<DaneIdentyfikacyjne>'
            .$id
            .($name !== '' ? '<Nazwa>'.e($name).'</Nazwa>' : '')
            .'</DaneIdentyfikacyjne>'
            .$address
            // FA(3) requires the two flags on every buyer: 1 = yes, 2 = no.
            // This shop does not sell to a JST subunit or VAT-group member.
            .'<JST>2</JST>'
            .'<GV>2</GV>'
            .'</Podmiot2>';
    }

    private function adnotacje(): string
    {
        return '<Adnotacje>'
            .'<P_16>2</P_16>'
            .'<P_17>2</P_17>'
            .'<P_18>2</P_18>'
            .'<P_18A>2</P_18A>'
            .'<Zwolnienie><P_19N>1</P_19N></Zwolnienie>'
            .'<NoweSrodkiTransportu><P_22N>1</P_22N></NoweSrodkiTransportu>'
            .'<P_23>2</P_23>'
            .'<PMarzy><P_PMarzyN>1</P_PMarzyN></PMarzy>'
            .'</Adnotacje>';
    }

    private function platnosc(Invoice $invoice): string
    {
        $due = ($invoice->due_date ?? now())->format('Y-m-d');

        return '<Platnosc>'
            .'<TerminPlatnosci><Termin>'.$due.'</Termin></TerminPlatnosci>'
            .'<FormaPlatnosci>6</FormaPlatnosci>'
            .'</Platnosc>';
    }

    /**
     * Group line items by VAT rate and produce P_13_x/P_14_x totals plus the
     * FaWiersz rows.
     */
    private function totals(Invoice $invoice, string &$lines): string
    {
        $groups = [];
        $rows = '';
        $n = 1;
        $grand = 0.0;

        foreach ($invoice->items as $item) {
            $qty = max(1, (int) ($item->qty ?? 1));
            // As the invoice was taxed (Invoice::lineTax): the line's own rate or the invoice's, none on an
            // invoice issued with tax off, and with prices that include tax the VAT is the part the gross holds.
            $line = $invoice->lineTax($item);
            $rate = $line['rate'];
            $net = round($line['net'], 2);
            $vat = round($line['vat'], 2);
            $grand += $net + $vat;

            $key = (string) $rate;
            if (! isset($groups[$key])) {
                $groups[$key] = ['rate' => $rate, 'net' => 0.0, 'vat' => 0.0];
            }
            $groups[$key]['net'] += $net;
            $groups[$key]['vat'] += $vat;

            $rows .= '<FaWiersz>'
                .'<NrWierszaFa>'.$n.'</NrWierszaFa>'
                .'<P_7>'.e((string) ($item->description ?? '')).'</P_7>'
                .'<P_8A>'.e((string) ($item->unit ?? 'szt.')).'</P_8A>'
                .'<P_8B>'.$this->qty($qty).'</P_8B>'
                .'<P_9A>'.$this->amount(round($line['net'] / $qty, 2)).'</P_9A>'
                .'<P_11>'.$this->amount($net).'</P_11>'
                .'<P_11Vat>'.$this->amount($vat).'</P_11Vat>'
                .'<P_12>'.$this->rateCode($rate).'</P_12>'
                .'</FaWiersz>';
            $n++;
        }

        $lines = $rows;

        $totals = '';
        foreach ($groups as $group) {
            [$netField, $vatField] = $this->rateFields($group['rate']);
            if ($netField === null) {
                continue;
            }
            $totals .= '<'.$netField.'>'.$this->amount($group['net']).'</'.$netField.'>';
            if ($vatField !== null) {
                $totals .= '<'.$vatField.'>'.$this->amount($group['vat']).'</'.$vatField.'>';
            }
        }

        $totals .= '<P_15>'.$this->amount($grand).'</P_15>';

        return $totals;
    }

    /** @return array{0: ?string, 1: ?string} [net field, vat field] */
    private function rateFields(float $rate): array
    {
        if ($rate >= 22) {
            return ['P_13_1', 'P_14_1'];
        }
        if ($rate >= 7) {
            return ['P_13_2', 'P_14_2'];
        }
        if ($rate >= 4) {
            return ['P_13_3', 'P_14_3'];
        }
        if ($rate > 0) {
            return ['P_13_5', 'P_14_5'];
        }

        return ['P_13_6_1', null];
    }

    private function rateCode(float $rate): string
    {
        // FA(3) requires the label for the zero rate: "0 KR" is the domestic
        // 0% rate this builder books under P_13_6_1. The bare "0" FA(2) used
        // is not in the FA(3) enumeration.
        if ($rate <= 0) {
            return '0 KR';
        }

        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    private function amount(float|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function qty(int $value): string
    {
        return number_format((float) $value, 0, '.', '');
    }

    private function sellerName(Invoice $invoice): string
    {
        $name = trim((string) $invoice->seller('name'));

        if ($name === '') {
            try {
                $name = trim((string) Setting::get('whitelabel_company_name', ''))
                    ?: trim((string) Setting::get('CompanyName', ''));
            } catch (\Throwable) {
                $name = '';
            }
        }

        return $name !== '' ? $name : (string) config('app.name', 'PNLCS');
    }

    private function sellerAddress(Invoice $invoice): string
    {
        // The seller block frozen on the invoice; old invoices fall back to the
        // live settings through Invoice::seller().
        $address = trim((string) preg_replace('/\s*[\r\n]+\s*/', ', ', (string) $invoice->seller('address')));
        $city = trim((string) $invoice->seller('postcode').' '.(string) $invoice->seller('city'));
        $line = implode(', ', array_filter([$address, $city]));

        return $line !== '' ? $line : 'Polska';
    }

    private function currency(Invoice $invoice): string
    {
        // The currency the invoice amounts are in, frozen at issue. A live
        // client currency may have changed since, or the client may be gone.
        return (string) ($invoice->source_currency ?: 'PLN');
    }
}
