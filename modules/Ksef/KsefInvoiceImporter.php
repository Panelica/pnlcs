<?php

namespace Modules\Ksef;

use App\Models\KsefImportedInvoice;
use App\Models\KsefImportRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Ksef\Support\ImportedInvoiceXml;
use Modules\Ksef\Support\Nip;
use Modules\Ksef\Support\RateLimitedException;
use Throwable;

/**
 * Imports the accountant's view of KSeF: invoices we issued (Subject1) and
 * invoices received (Subject2). The local KsefInvoice table remains the
 * submission log; imported documents are a separate read-only registry.
 */
class KsefInvoiceImporter
{
    public function __construct(private readonly KsefClient $client) {}

    /** @return array{status: string, fetched: int, created: int, updated: int, errors: int, message: string} */
    public function import(?CarbonInterface $from = null): array
    {
        $settings = KsefSettings::resolve();

        if (! KsefSettings::configured()) {
            return $this->result('error', 0, 0, 0, 0, __('messages.ksef.missing_credentials'));
        }

        $environment = (string) $settings['environment'];

        // A partial run covered its metadata ranges; only the XML download
        // failed for some invoices. Use it as the anchor so a single download
        // error does not force a full-year re-import on every schedule tick.
        // Runs and invoices belong to one KSeF environment: switching
        // integration/demo -> prod starts its own first import instead of
        // reusing the test environment's cursor.
        $last = KsefImportRun::where('environment', $environment)
            ->whereIn('status', ['ok', 'partial'])
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->first();

        // Sales are fetched before costs, so a run that failed may have stored
        // one direction and not reached the other: each starts from its own.
        $starts = [];
        foreach (['sales', 'cost'] as $direction) {
            $starts[$direction] = $this->startFor($direction, $environment, $last, $from);
        }

        // The run is logged with the wider of the two.
        [$from, $dateType] = $starts['cost'][0]->lessThan($starts['sales'][0]) ? $starts['cost'] : $starts['sales'];
        $to = CarbonImmutable::now();

        $run = KsefImportRun::create([
            'environment' => $environment,
            'started_at' => now(),
            'last_activity_at' => now(),
            'status' => 'running',
            'date_type' => $dateType,
            'from_date' => $from,
            'to_date' => $to,
        ]);

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $errors = 0;
        $xmlAttempted = [];

        try {
            $token = $this->client->authenticate($settings);
            $endpoint = rtrim((string) $settings['endpoint'], '/');

            foreach ([['Subject1', 'sales'], ['Subject2', 'cost']] as [$subject, $direction]) {
                [$directionFrom, $dateType] = $starts[$direction];

                foreach ($this->ranges($directionFrom, $to) as [$rangeFrom, $rangeTo]) {
                    // KSeF's pageOffset is a page index (0 = first page), not
                    // an item offset. Sending 100 after the first page asked
                    // for item 10 000 and failed with HTTP 400 (code 21405).
                    $page = 0;
                    $pages = 0;

                    do {
                        $response = $this->withTokenRefresh(
                            fn (string $accessToken) => $this->client->queryInvoiceMetadata(
                                $accessToken,
                                $endpoint,
                                $subject,
                                $rangeFrom->toIso8601String(),
                                $rangeTo->toIso8601String(),
                                $dateType,
                                $page,
                                100,
                            ),
                            $token,
                            $settings,
                        );

                        $invoices = $response['invoices'] ?? $response['data'] ?? [];
                        if (! is_array($invoices)) {
                            $invoices = [];
                        }

                        foreach ($invoices as $metadata) {
                            if (! is_array($metadata)) {
                                continue;
                            }

                            $fetched++;
                            $ksefNumber = (string) ($metadata['ksefNumber'] ?? $metadata['ksef_number'] ?? '');

                            if ($ksefNumber === '') {
                                $errors++;
                                $this->touchRun($run, $fetched, $created, $updated, $errors);

                                continue;
                            }

                            $existing = KsefImportedInvoice::where('environment', $environment)
                                ->where('ksef_number', $ksefNumber)
                                ->first();
                            $xml = filled($existing?->xml) ? $existing->xml : null;

                            if ($xml === null) {
                                $xmlAttempted[$ksefNumber] = true;

                                try {
                                    $xml = $this->withTokenRefresh(
                                        fn (string $accessToken) => $this->client->downloadInvoice($accessToken, $endpoint, $ksefNumber),
                                        $token,
                                        $settings,
                                    );
                                } catch (RateLimitedException $e) {
                                    throw $e;
                                } catch (Throwable $e) {
                                    $xml = null;
                                    $errors++;
                                    Log::warning('KSeF import: XML download failed', ['ksef_number' => $ksefNumber, 'error' => $e->getMessage()]);
                                }
                            }

                            $record = $this->record($metadata, $direction, $xml, $ksefNumber, $environment, $existing);

                            if ($record !== null) {
                                if ($record->wasRecentlyCreated) {
                                    $created++;
                                } else {
                                    $updated++;
                                }
                            }

                            $this->touchRun($run, $fetched, $created, $updated, $errors);
                        }

                        $count = count($invoices);
                        $page++;
                        $pages++;
                    } while ($count === 100 && $pages < 100);
                }
            }

            $this->backfillMissingXml($token, $endpoint, $environment, $xmlAttempted, $settings, $run, $fetched, $created, $updated, $errors);
            $this->repairXmlAmounts($environment, $run, $fetched, $created, $updated, $errors);

            $run->update([
                'finished_at' => now(),
                'last_activity_at' => now(),
                'status' => $errors > 0 ? 'partial' : 'ok',
                'fetched' => $fetched,
                'created' => $created,
                'updated' => $updated,
                'errors' => $errors,
                'message' => __('messages.ksef.import_ok'),
            ]);

            return $this->result($errors > 0 ? 'partial' : 'ok', $fetched, $created, $updated, $errors, __('messages.ksef.import_ok'));
        } catch (Throwable $e) {
            Log::error('KSeF import failed', ['error' => $e->getMessage()]);

            $run->update([
                'finished_at' => now(),
                'last_activity_at' => now(),
                'status' => 'error',
                'fetched' => $fetched,
                'created' => $created,
                'updated' => $updated,
                'errors' => $errors + 1,
                'message' => $e->getMessage(),
            ]);

            return $this->result('error', $fetched, $created, $updated, $errors + 1, $e->getMessage());
        }
    }

    /**
     * Where one direction is fetched from, and which date KSeF filters on.
     *
     * @return array{0: CarbonImmutable, 1: string}
     */
    private function startFor(string $direction, string $environment, ?KsefImportRun $last, ?CarbonInterface $from): array
    {
        $latestStored = KsefImportedInvoice::where('environment', $environment)
            ->where('direction', $direction)
            ->whereNotNull('permanent_storage_date')
            ->max('permanent_storage_date');

        if ($from !== null) {
            return [CarbonImmutable::instance($from), $last === null && $latestStored === null ? 'Issue' : 'PermanentStorage'];
        }

        if ($last !== null) {
            return [CarbonImmutable::instance($last->to_date)->subDay(), 'PermanentStorage'];
        }

        if ($latestStored !== null) {
            // Earlier runs may have ended as "error" after fetching most
            // invoices (e.g. token expiry or a 429). Resume from what is
            // already stored instead of re-downloading the whole year.
            return [CarbonImmutable::parse($latestStored)->subDay(), 'PermanentStorage'];
        }

        return [CarbonImmutable::now()->startOfYear(), 'Issue'];
    }

    /**
     * KSeF accepts at most three months in one metadata query. Split a first
     * import (the current year) and any long incremental gap into safe ranges.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function ranges(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ranges = [];
        $start = $from;

        while ($start->lessThanOrEqualTo($to)) {
            $end = $start->addMonthsNoOverflow(3)->subSecond();

            if ($end->greaterThan($to)) {
                $end = $to;
            }

            $ranges[] = [$start, $end];
            $start = $end->addSecond();
        }

        return $ranges;
    }

    /**
     * Download XML for older imported invoices that still have no document.
     * A failed download keeps the metadata row and is retried on a later run.
     *
     * @param  array<string, bool>  $attempted  KSeF numbers already tried in this run
     */
    private function backfillMissingXml(
        string $token,
        string $endpoint,
        string $environment,
        array $attempted,
        array $settings,
        KsefImportRun $run,
        int $fetched,
        int $created,
        int &$updated,
        int &$errors,
    ): void {
        $limit = (int) config('ksef.import.backfill_per_run', 200);
        if ($limit <= 0) {
            return;
        }

        $query = KsefImportedInvoice::query()
            ->where('environment', $environment)
            ->where(function ($q): void {
                $q->whereNull('xml')->orWhere('xml', '');
            })
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->limit($limit);

        if ($attempted !== []) {
            $query->whereNotIn('ksef_number', array_keys($attempted));
        }

        foreach ($query->pluck('ksef_number') as $ksefNumber) {
            try {
                $xml = $this->withTokenRefresh(
                    fn (string $accessToken) => $this->client->downloadInvoice($accessToken, $endpoint, (string) $ksefNumber),
                    $token,
                    $settings,
                );
                KsefImportedInvoice::where('environment', $environment)->where('ksef_number', $ksefNumber)->update([
                    'xml' => $xml,
                    'imported_at' => now(),
                    'updated_at' => now(),
                ]);
                $updated++;
            } catch (RateLimitedException $e) {
                throw $e;
            } catch (Throwable $e) {
                $errors++;
                Log::warning('KSeF import: XML backfill failed', ['ksef_number' => $ksefNumber, 'error' => $e->getMessage()]);
            }

            $this->touchRun($run, $fetched, $created, $updated, $errors);
        }
    }

    /**
     * Some FA(3) variants (for example advance invoices) report zero header
     * totals in KSeF metadata even though their line items carry the value.
     * Repair those stored amounts from the already downloaded XML.
     */
    private function repairXmlAmounts(
        string $environment,
        KsefImportRun $run,
        int $fetched,
        int $created,
        int &$updated,
        int &$errors,
    ): void {
        $rows = KsefImportedInvoice::query()
            ->where('environment', $environment)
            ->whereNotNull('xml')
            ->where('xml', '<>', '')
            ->where(function ($query): void {
                foreach (['net', 'vat', 'gross'] as $column) {
                    $query->orWhereNull($column)->orWhere($column, 0);
                }
            })
            ->get();

        foreach ($rows as $row) {
            $totals = ImportedInvoiceXml::parse($row->xml)['totals'] ?? [];
            $updates = [];

            foreach (['net', 'vat', 'gross'] as $key) {
                $current = $row->{$key};
                $fromXml = $totals[$key] ?? 0.0;

                if (($current === null || (float) $current == 0.0) && (float) $fromXml > 0.0) {
                    $updates[$key] = $fromXml;
                }
            }

            if ($updates !== []) {
                $row->update($updates);
                $updated++;
                $this->touchRun($run, $fetched, $created, $updated, $errors);
            }
        }
    }

    private function touchRun(KsefImportRun $run, int $fetched, int $created, int $updated, int $errors): void
    {
        $run->forceFill([
            'fetched' => $fetched,
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'last_activity_at' => now(),
        ])->save();
    }

    /**
     * KSeF access tokens expire during a long throttled import. Refresh the
     * token once and retry the request when the API answers 401.
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    private function withTokenRefresh(callable $callback, string &$token, array $settings): mixed
    {
        try {
            return $callback($token);
        } catch (RequestException $e) {
            if (! $e->response || $e->response->status() !== 401) {
                throw $e;
            }

            $token = $this->client->authenticate($settings);

            return $callback($token);
        }
    }

    private function record(array $metadata, string $direction, ?string $xml, string $ksefNumber, string $environment, ?KsefImportedInvoice $existing = null): ?KsefImportedInvoice
    {
        $parsed = $this->parseXml($xml);
        $xmlTotals = filled($xml) ? ImportedInvoiceXml::parse($xml)['totals'] : null;

        $seller = $this->party($metadata, 'seller', 'subject1');
        $buyer = $this->party($metadata, 'buyer', 'subject2');
        $sellerNip = Nip::normalize($seller['nip'] ?? $parsed['seller_nip'] ?? '');
        $ourNip = Nip::normalize((string) KsefSettings::resolve()['nip']);

        // Subject2 should be an invoice issued *to* us. Test/self-billing data
        // can return an invoice where our NIP is both sides; it is not a cost
        // invoice and must not appear in the costs tab.
        if ($direction === 'cost' && $sellerNip !== '' && $sellerNip === $ourNip) {
            return null;
        }

        return KsefImportedInvoice::updateOrCreate(
            ['environment' => $environment, 'ksef_number' => $ksefNumber],
            [
                'direction' => $direction,
                'invoice_number' => $this->value($metadata, ['invoiceNumber', 'invoice_number']) ?? $parsed['invoice_number'],
                'issue_date' => $this->date($this->value($metadata, ['issueDate', 'issue_date'])) ?? $parsed['issue_date'],
                'invoicing_date' => $this->localDate($this->value($metadata, ['invoicingDate', 'invoicing_date'])),
                'acquisition_date' => $this->localDate($this->value($metadata, ['acquisitionDate', 'acquisition_date'])),
                'permanent_storage_date' => $this->localDate($this->value($metadata, ['permanentStorageDate', 'permanent_storage_date'])),
                'seller_nip' => $sellerNip,
                'seller_name' => $seller['name'] ?? $parsed['seller_name'],
                'buyer_nip' => Nip::normalize($buyer['nip'] ?? $parsed['buyer_nip'] ?? ''),
                'buyer_name' => $buyer['name'] ?? $parsed['buyer_name'],
                'net' => $this->pickAmount($this->amount($metadata, ['netAmount', 'net_amount']), $xmlTotals['net'] ?? null, $parsed['net'] ?? null),
                'vat' => $this->pickAmount($this->amount($metadata, ['vatAmount', 'vat_amount']), $xmlTotals['vat'] ?? null, $parsed['vat'] ?? null),
                'gross' => $this->pickAmount($this->amount($metadata, ['grossAmount', 'gross_amount']), $xmlTotals['gross'] ?? null, $parsed['gross'] ?? null),
                'currency' => $this->value($metadata, ['currency', 'currencyCode']) ?? $parsed['currency'],
                'metadata' => $metadata,
                'xml' => $xml ?? $existing?->xml,
                'imported_at' => now(),
            ]
        );
    }

    /** @return array<string, mixed> */
    private function party(array $metadata, string $key, string $fallback): array
    {
        $party = $metadata[$key] ?? $metadata[$fallback] ?? [];

        if (! is_array($party)) {
            return [];
        }

        $identifier = $party['identifier'] ?? null;
        $nestedNip = is_array($identifier) ? ($identifier['value'] ?? null) : null;

        return [
            'nip' => $party['nip'] ?? $party['NIP'] ?? $nestedNip,
            'name' => $party['name'] ?? $party['fullName'] ?? $party['Nazwa'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function parseXml(?string $xml): array
    {
        if ($xml === null || trim($xml) === '') {
            return [];
        }

        try {
            $doc = new \DOMDocument;
            $doc->loadXML($xml, LIBXML_NONET);

            $xpath = new \DOMXPath($doc);
            $text = function (string $query) use ($xpath): ?string {
                $node = $xpath->query($query)->item(0);

                return $node ? trim((string) $node->nodeValue) : null;
            };

            $net = 0.0;
            $vat = 0.0;
            foreach ($xpath->query('//*[starts-with(local-name(), "P_13")]') as $node) {
                $net += (float) str_replace(',', '.', trim((string) $node->nodeValue));
            }
            foreach ($xpath->query('//*[starts-with(local-name(), "P_14")]') as $node) {
                $vat += (float) str_replace(',', '.', trim((string) $node->nodeValue));
            }

            return [
                'invoice_number' => $text('//*[local-name()="P_2"]'),
                'issue_date' => $this->date($text('//*[local-name()="P_1"]')),
                'seller_nip' => $text('//*[local-name()="Podmiot1"]//*[local-name()="NIP"]'),
                'seller_name' => $text('//*[local-name()="Podmiot1"]//*[local-name()="Nazwa"]'),
                'buyer_nip' => $text('//*[local-name()="Podmiot2"]//*[local-name()="NIP"]'),
                'buyer_name' => $text('//*[local-name()="Podmiot2"]//*[local-name()="Nazwa"]'),
                'net' => round($net, 2) ?: null,
                'vat' => round($vat, 2) ?: null,
                'gross' => round($net + $vat, 2) ?: null,
                'currency' => $text('//*[local-name()="KodWaluty"]'),
            ];
        } catch (Throwable) {
            return [];
        }
    }

    private function value(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return null;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A KSeF metadata timestamp is an instant in UTC (e.g. the KSeF number
     * assigned at 23:34 UTC is 00:34 the next day in Warsaw). Store the date
     * the operator sees, not the UTC calendar day; a date-only value stays as
     * it is because it is already a calendar date.
     */
    private function localDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $text = trim((string) $value);

            if ($text === '') {
                return null;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
                return Carbon::parse($text)->toDateString();
            }

            return Carbon::parse($text)->timezone(display_tz())->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function pickAmount(?float $metadata, ?float $xml, ?float $fallback): ?float
    {
        if ($metadata !== null && ! ($metadata == 0.0 && $xml !== null && $xml > 0.0)) {
            return $metadata;
        }

        if ($xml !== null && ($xml != 0.0 || $metadata === null)) {
            return $xml;
        }

        return $fallback ?? $metadata;
    }

    private function amount(array $data, array $keys): ?float
    {
        $value = $this->value($data, $keys);

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function result(string $status, int $fetched, int $created, int $updated, int $errors, string $message): array
    {
        return compact('status', 'fetched', 'created', 'updated', 'errors', 'message');
    }
}
