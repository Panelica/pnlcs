<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\KsefImportedInvoice;
use App\Models\KsefImportRun;
use App\Models\Setting;
use Carbon\Carbon;
use Modules\Ksef\KsefClient;
use Modules\Ksef\KsefInvoiceImporter;

/*
 * KSeF metadata timestamps are UTC instants: the invoice in the example was
 * accepted at 2026-12-31 23:34 UTC, which is 2027-01-01 00:34 in Warsaw. The
 * import must keep the document date (P_1 / issueDate = 2026-12-31) and store
 * the KSeF receipt/storage dates on the operator's calendar day (2027-01-01).
 */

beforeEach(function () {
    KsefImportRun::query()->delete();
    KsefImportedInvoice::query()->delete();
    AddonSetting::where('addon', 'ksef')->delete();
    AddonSetting::setSetting('ksef', 'environment', 'integration');
    AddonSetting::setSetting('ksef', 'nip', 'PL6482409327');
    AddonSetting::setSetting('ksef', 'private_key', 'test-key');
    AddonSetting::setSetting('ksef', 'certificate', 'test-cert');
    Setting::set('Timezone', 'Europe/Warsaw');
});

test('imported KSeF timestamps are stored as the operator calendar day', function () {
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->twice()->andReturnUsing(function ($token, $endpoint, $subject) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }

        return ['invoices' => [[
            'ksefNumber' => '6482409327-20270101-TEST-01',
            'invoiceNumber' => 'FV-2026/12-000025',
            'issueDate' => '2026-12-31',
            'invoicingDate' => '2026-12-31T23:34:32.926743+00:00',
            'acquisitionDate' => '2026-12-31T23:34:33.008947+00:00',
            'permanentStorageDate' => '2026-12-31T23:34:33.889718+00:00',
            'seller' => ['nip' => '6482409327', 'name' => 'Seller'],
            'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->once()->andReturn('<Faktura><P_1>2026-12-31</P_1><P_2>FV-2026/12-000025</P_2></Faktura>');
    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-12-01'));
    $row = KsefImportedInvoice::where('direction', 'sales')->sole();

    expect($result['status'])->toBe('ok')
        ->and($row->issue_date->toDateString())->toBe('2026-12-31')
        ->and($row->invoicing_date->toDateString())->toBe('2027-01-01')
        ->and($row->acquisition_date->toDateString())->toBe('2027-01-01')
        ->and($row->permanent_storage_date->toDateString())->toBe('2027-01-01');
});

test('the imported invoice view shows the document date next to the received date', function () {
    $admin = Admin::factory()->create();

    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '6482409327-20270101-TEST-02',
        'direction' => 'sales',
        'invoice_number' => 'FV-2026/12-000025',
        'issue_date' => '2026-12-31',
        'acquisition_date' => '2027-01-01',
        'seller_nip' => '6482409327',
        'buyer_name' => 'Buyer',
        'gross' => 123,
        'currency' => 'PLN',
        'imported_at' => now(),
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index', ['tab' => 'sales', 'year' => 2026, 'month' => 0]))
        ->assertOk()
        ->assertSee(__('messages.ksef.issue_date'))
        ->assertSee(__('messages.ksef.received_date'))
        ->assertSee('31/12/2026')
        ->assertSee('01/01/2027');
});
