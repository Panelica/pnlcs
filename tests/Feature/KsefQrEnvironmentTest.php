<?php

use App\Models\AddonSetting;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\KsefImportedInvoice;
use App\Models\KsefInvoice;
use App\Models\Setting;
use App\Services\InvoicePdfService;
use Modules\Ksef\Support\QrVerificationLink;

/*
 * The old QR pointed at ksef.mf.gov.pl/web/verify?nr=... (KSeF 1.x) and the
 * Ministry's verifier rejects it. KSeF 2.0 KOD I is:
 * {qr-host}/invoice/{seller NIP}/{P_1 as DD-MM-YYYY}/{SHA-256 of raw XML, Base64URL}.
 */

const QR_SAMPLE_HASH = 'NPEq4AAK24W17s_yWUWhu-tg-gVJ1o4ipU0dqjQyhFY';

function qrSampleXml(?string $nip = '6482409327', ?string $issueDate = '2026-12-31'): string
{
    $nip = $nip ?? '6482409327';
    $issueDate = $issueDate ?? '2026-12-31';

    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Faktura xmlns="http://crd.gov.pl/wzor/2025/06/25/13775/">
  <Naglowek><P_1>{$issueDate}</P_1></Naglowek>
  <Podmiot1><DaneIdentyfikacyjne><NIP>{$nip}</NIP></DaneIdentyfikacyjne></Podmiot1>
  <Fa><P_2>FV-2026/12-000025</P_2></Fa>
</Faktura>
XML;
}

function qrUrlFor(KsefInvoice $record): ?string
{
    $service = app(InvoicePdfService::class);

    return (new ReflectionMethod($service, 'ksefVerificationUrl'))->invoke($service, $record);
}

function qrAcceptedRecord(?string $xml = null, string $number = '6482409327-20270101-ABCDEF-01'): KsefInvoice
{
    $client = Client::factory()->create();
    $invoice = Invoice::factory()->create(['client_id' => $client->id, 'status' => 'paid']);

    return KsefInvoice::create([
        'invoice_id' => $invoice->id,
        'status' => 'accepted',
        'ksef_number' => $number,
        'accepted_at' => now(),
        'request_xml' => $xml,
    ]);
}

beforeEach(function () {
    Setting::set('addon_ksef_active', '1');
});

it('builds the KOD I verification link for production', function () {
    expect(QrVerificationLink::forInvoiceXml(qrSampleXml(), 'prod'))
        ->toBe('https://qr.ksef.mf.gov.pl/invoice/6482409327/31-12-2026/'.QR_SAMPLE_HASH);
});

it('points the verification link at the matching test or demo host', function (string $env, string $host) {
    expect(QrVerificationLink::forInvoiceXml(qrSampleXml(), $env))
        ->toBe($host.'/invoice/6482409327/31-12-2026/'.QR_SAMPLE_HASH);
})->with([
    ['integration', 'https://qr-test.ksef.mf.gov.pl'],
    ['demo', 'https://qr-demo.ksef.mf.gov.pl'],
]);

it('normalises the seller NIP and formats P_1 as DD-MM-YYYY', function () {
    $url = QrVerificationLink::forInvoiceXml(qrSampleXml('PL 648-240-93-27'), 'prod');

    expect($url)->toStartWith('https://qr.ksef.mf.gov.pl/invoice/6482409327/31-12-2026/')
        ->and(substr($url, strrpos($url, '/') + 1))->toHaveLength(43)
        ->and($url)->not->toContain('=');
});

it('returns null for missing, malformed or undated XML', function () {
    expect(QrVerificationLink::forInvoiceXml('', 'prod'))->toBeNull()
        ->and(QrVerificationLink::forInvoiceXml('<Faktura>', 'prod'))->toBeNull()
        ->and(QrVerificationLink::forInvoiceXml(qrSampleXml(nip: null, issueDate: '2026-02-30'), 'prod'))->toBeNull()
        ->and(QrVerificationLink::forInvoiceXml(qrSampleXml(), 'unknown'))->toBeNull();
});

it('uses the operator environment for the invoice QR', function () {
    AddonSetting::setSetting('ksef', 'environment', 'prod');
    $record = qrAcceptedRecord(qrSampleXml());

    expect(qrUrlFor($record))->toBe('https://qr.ksef.mf.gov.pl/invoice/6482409327/31-12-2026/'.QR_SAMPLE_HASH);

    AddonSetting::setSetting('ksef', 'environment', 'integration');

    expect(qrUrlFor($record))->toBe('https://qr-test.ksef.mf.gov.pl/invoice/6482409327/31-12-2026/'.QR_SAMPLE_HASH);
});

it('includes the new QR in the invoice PDF data and falls back to the imported XML', function () {
    AddonSetting::setSetting('ksef', 'environment', 'prod');

    $withSubmission = qrAcceptedRecord(qrSampleXml(), '6482409327-20270101-ABCDEF-02');
    $info = app(InvoicePdfService::class)->ksefInfo($withSubmission->invoice->fresh());

    expect($info)->not->toBeNull()
        ->and($info['number'])->toBe('6482409327-20270101-ABCDEF-02')
        ->and($info['qr'])->toStartWith('data:image/png;base64,');

    $withoutSubmission = qrAcceptedRecord(null, '6482409327-20270101-ABCDEF-03');
    expect(app(InvoicePdfService::class)->ksefInfo($withoutSubmission->invoice->fresh())['qr'])->toBe('');

    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '6482409327-20270101-ABCDEF-03',
        'direction' => 'sales',
        'issue_date' => '2026-12-31',
        'xml' => qrSampleXml(),
        'imported_at' => now(),
    ]);

    expect(app(InvoicePdfService::class)->ksefInfo($withoutSubmission->invoice->fresh())['qr'])
        ->toStartWith('data:image/png;base64,');
});

it('no longer contains the old KSeF 1.x verify URL', function () {
    expect(file_get_contents(app_path('Services/InvoicePdfService.php')))
        ->not->toContain('ksef.mf.gov.pl/web/verify')
        ->not->toContain('ksef-test.mf.gov.pl/web/verify');
});
