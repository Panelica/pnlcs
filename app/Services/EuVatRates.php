<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The standard VAT rate of every EU member state, as in force today.
 *
 * pnlcs:tax-rates-update stores them on the tax rules, the way
 * pnlcs:currency-update stores exchange rates. Asked first of the
 * Commission's own database (TEDB), then of a public list kept by
 * volunteers when the Commission does not answer.
 */
class EuVatRates
{
    /** The Commission's "Taxes in Europe Database" VAT retrieval service (SOAP). */
    public const TEDB_URL = 'https://ec.europa.eu/taxation_customs/tedb/ws/';

    /** github.com/ibericode/vat-rates: one JSON file, rates with their start dates. */
    public const LIST_URL = 'https://raw.githubusercontent.com/ibericode/vat-rates/master/vat-rates.json';

    /** The member states, by ISO code (Greece as GR). */
    public const MEMBER_STATES = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** No member state may set a standard rate under 15% (directive 2006/112/EC); none is near 30%. */
    private const LOWEST = 15.0;

    private const HIGHEST = 30.0;

    private const TYPES = 'urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService:types';

    /**
     * Try the sources in order.
     *
     * @return array{source: string, rates: array<string, float>}|null country (ISO code, Greece as GR) => rate
     */
    public function standardRates(): ?array
    {
        $rates = $this->fromTedb();
        if ($rates) {
            return ['source' => 'European Commission (TEDB)', 'rates' => $rates];
        }

        $rates = $this->fromList();
        if ($rates) {
            return ['source' => 'ibericode/vat-rates', 'rates' => $rates];
        }

        return null;
    }

    /** @return array<string, float> */
    private function fromTedb(): array
    {
        // The Commission calls Greece EL, as VIES does.
        $codes = array_map(fn (string $country): string => $country === 'GR' ? 'EL' : $country, self::MEMBER_STATES);
        $body = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"'
            .' xmlns:m="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService" xmlns:t="'.self::TYPES.'">'
            .'<soapenv:Body><m:retrieveVatRatesReqMsg><t:memberStates>'
            .implode('', array_map(fn (string $code): string => "<t:isoCode>{$code}</t:isoCode>", $codes))
            .'</t:memberStates><t:situationOn>'.now()->toDateString().'</t:situationOn>'
            .'</m:retrieveVatRatesReqMsg></soapenv:Body></soapenv:Envelope>';

        try {
            $answer = Http::timeout(60)
                ->withHeaders(['SOAPAction' => 'urn:ec.europa.eu:taxud:tedb:services:v1:VatRetrievalService/RetrieveVatRates'])
                ->withBody($body, 'text/xml; charset=utf-8')
                ->post(self::TEDB_URL);

            if (! $answer->successful()) {
                Log::warning('Tax rates update: TEDB refused', ['status' => $answer->status(), 'body' => mb_substr((string) $answer->body(), 0, 300)]);

                return [];
            }

            $document = new \DOMDocument;
            if (! @$document->loadXML((string) $answer->body(), LIBXML_NONET | LIBXML_PARSEHUGE)) {
                Log::warning('Tax rates update: TEDB answer is not XML');

                return [];
            }

            $rates = [];
            foreach ($document->getElementsByTagNameNS(self::TYPES, 'vatRateResults') as $result) {
                $text = fn (\DOMElement $in, string $name): string => trim((string) $in->getElementsByTagNameNS(self::TYPES, $name)->item(0)?->textContent);
                $rate = $result->getElementsByTagNameNS(self::TYPES, 'rate')->item(0);

                // The first "type" of a result is STANDARD or REDUCED; the one
                // inside "rate" says whether a number follows.
                if (! $rate instanceof \DOMElement || $text($result, 'type') !== 'STANDARD' || $text($rate, 'type') !== 'DEFAULT') {
                    continue;
                }

                $country = $text($result, 'memberState') === 'EL' ? 'GR' : $text($result, 'memberState');
                $value = (float) $text($rate, 'value');

                // A state lists its regional standard rates too (Canary
                // Islands 7%): the mainland one is the highest.
                if (self::plausible($value) && $value > ($rates[$country] ?? 0.0)) {
                    $rates[$country] = $value;
                }
            }

            return array_intersect_key($rates, array_flip(self::MEMBER_STATES));
        } catch (\Throwable $e) {
            Log::warning('Tax rates update: TEDB failed: '.$e->getMessage());

            return [];
        }
    }

    /** @return array<string, float> */
    private function fromList(): array
    {
        try {
            $answer = Http::timeout(20)->get(self::LIST_URL);
            $items = $answer->successful() ? $answer->json('items') : null;
            if (! is_array($items)) {
                Log::warning('Tax rates update: the public list gave no rates', ['status' => $answer->status()]);

                return [];
            }

            $today = now()->toDateString();
            $rates = [];
            foreach (self::MEMBER_STATES as $country) {
                // Each country has its periods, a rate announced for later
                // among them: the one in force started last, not after today.
                /** @var array<int|string, mixed> $periods */
                $periods = is_array($items[$country] ?? null) ? $items[$country] : [];
                $inForce = collect($periods)
                    ->filter(fn ($period): bool => is_array($period) && self::startOf($period) <= $today)
                    ->sortByDesc(fn (array $period): string => self::startOf($period))
                    ->first();
                $value = $inForce['rates']['standard'] ?? null;

                if (is_numeric($value) && self::plausible((float) $value)) {
                    $rates[$country] = (float) $value;
                }
            }

            return $rates;
        } catch (\Throwable $e) {
            Log::warning('Tax rates update: the public list failed: '.$e->getMessage());

            return [];
        }
    }

    /**
     * The day a period of the public list starts; "0000-01-01" there means
     * "always", and anything unreadable sorts as the far future.
     *
     * @param  array<string, mixed>  $period
     */
    private static function startOf(array $period): string
    {
        $from = (string) ($period['effective_from'] ?? '');
        if (str_starts_with($from, '0000')) {
            return '0001-01-01';
        }

        try {
            return Carbon::parse($from)->toDateString();
        } catch (\Throwable) {
            return '9999-12-31';
        }
    }

    private static function plausible(float $rate): bool
    {
        return $rate >= self::LOWEST && $rate <= self::HIGHEST;
    }
}
