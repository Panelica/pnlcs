<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\KsefImportedInvoice;
use App\Models\KsefImportRun;
use App\Models\KsefInvoice;
use Carbon\Carbon;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Modules\Ksef\KsefClient;
use Modules\Ksef\KsefImportLauncher;
use Modules\Ksef\KsefInvoiceImporter;
use Modules\Ksef\KsefSettings;
use Modules\Ksef\Support\ImportedInvoiceXml;
use Modules\Ksef\Support\RateLimitedException;

beforeEach(function () {
    KsefImportRun::query()->delete();
    KsefImportedInvoice::query()->delete();
    AddonSetting::where('addon', 'ksef')->delete();
    AddonSetting::setSetting('ksef', 'environment', 'integration');
});

function ksefImportConfigured(): void
{
    AddonSetting::setSetting('ksef', 'nip', 'PL6482409327');
    AddonSetting::setSetting('ksef', 'private_key', 'test-key');
    AddonSetting::setSetting('ksef', 'certificate', 'test-cert');
}

it('imports sales and cost invoices from KSeF without duplicating them', function () {
    ksefImportConfigured();

    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->twice()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->times(4)->andReturnUsing(function ($token, $endpoint, $subject) {
        return ['invoices' => [[
            'ksefNumber' => $subject === 'Subject1' ? '1111111111-20260101-ABC-01' : '2222222222-20260101-DEF-02',
            'invoiceNumber' => $subject === 'Subject1' ? 'FV-1' : 'FK-2',
            'issueDate' => '2026-11-20',
            'seller' => ['nip' => $subject === 'Subject1' ? 'PL6482409327' : '5261040828', 'name' => 'Supplier'],
            'buyer' => ['nip' => $subject === 'Subject1' ? '5261040828' : 'PL6482409327', 'name' => 'Buyer'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->twice()->andReturn('<Faktura><P_1>2026-11-20</P_1><P_2>FV-1</P_2></Faktura>');

    app()->instance(KsefClient::class, $client);

    $importer = app(KsefInvoiceImporter::class);
    $first = $importer->import(Carbon::parse('2026-11-01'));
    $second = $importer->import(Carbon::parse('2026-11-01'));

    expect($first['status'])->toBe('ok')
        ->and($first['created'])->toBe(2)
        ->and($second['updated'])->toBe(2)
        ->and(KsefImportedInvoice::count())->toBe(2)
        ->and(KsefImportedInvoice::where('direction', 'sales')->value('seller_nip'))->toBe('6482409327')
        ->and(KsefImportedInvoice::where('direction', 'cost')->value('buyer_nip'))->toBe('6482409327');
});

it('shows sent invoices by default and imported invoices in their tabs', function () {
    $admin = Admin::factory()->create();
    $client = Client::factory()->create();
    $invoice = Invoice::factory()->create(['client_id' => $client->id, 'total' => 10]);

    KsefInvoice::create([
        'invoice_id' => $invoice->id,
        'status' => 'accepted',
        'ksef_number' => '1111111111-20260101-ABC-01',
        'sent_at' => now(),
        'accepted_at' => now(),
    ]);

    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '3333333333-20260101-GHI-03',
        'direction' => 'sales',
        'invoice_number' => 'SALE-1',
        'issue_date' => now()->toDateString(),
        'seller_nip' => '6482409327',
        'buyer_name' => 'Sales buyer',
        'imported_at' => now(),
    ]);
    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '4444444444-20260101-JKL-04',
        'direction' => 'cost',
        'invoice_number' => 'COST-1',
        'issue_date' => now()->toDateString(),
        'seller_name' => 'Cost seller',
        'buyer_nip' => '6482409327',
        'imported_at' => now(),
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index'))
        ->assertOk()
        ->assertSee('<i class="fas fa-file-invoice-dollar"></i>', false)
        ->assertSee(__('messages.ksef.tab_sent'))
        ->assertDontSee('SALE-1')
        ->assertDontSee('COST-1');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index', ['tab' => 'sales', 'year' => now()->year, 'month' => now()->month]))
        ->assertOk()
        ->assertSee('SALE-1')
        ->assertDontSee('COST-1');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index', ['tab' => 'costs', 'year' => now()->year, 'month' => now()->month]))
        ->assertOk()
        ->assertSee('COST-1');
});

it('splits the first KSeF import into ranges of at most three months', function () {
    ksefImportConfigured();

    $ranges = [];
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(
        function ($token, $endpoint, $subject, $from, $to) use (&$ranges) {
            $ranges[] = [Carbon::parse($from), Carbon::parse($to)];

            return ['invoices' => []];
        }
    );
    app()->instance(KsefClient::class, $client);

    app(KsefInvoiceImporter::class)->import();

    expect($ranges)->not->toBeEmpty();

    foreach ($ranges as [$from, $to]) {
        expect($to->lessThanOrEqualTo($from->copy()->addMonthsNoOverflow(3)))->toBeTrue();
    }
});

it('does not classify our own invoice as a cost invoice', function () {
    ksefImportConfigured();

    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->twice()->andReturnUsing(function () {
        return ['invoices' => [[
            'ksefNumber' => '5555555555-20260101-MNO-05',
            'invoiceNumber' => 'SELF-1',
            'issueDate' => '2026-11-20',
            'seller' => ['nip' => '6482409327', 'name' => 'Our company'],
            'buyer' => ['identifier' => ['value' => '6482409327'], 'name' => 'Our company'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->once()->andReturn('<Faktura><P_1>2026-11-20</P_1><P_2>SELF-1</P_2></Faktura>');

    app()->instance(KsefClient::class, $client);
    app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect(KsefImportedInvoice::where('direction', 'cost')->count())->toBe(0)
        ->and(KsefImportedInvoice::where('direction', 'sales')->count())->toBe(1);
});

it('opens an imported invoice and downloads its XML', function () {
    $admin = Admin::factory()->create();
    $imported = KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '7777777777-20261120-XML-07',
        'direction' => 'sales',
        'invoice_number' => 'XML-SALE-7',
        'issue_date' => '2026-11-20',
        'seller_nip' => '6482409327',
        'seller_name' => 'Our company',
        'buyer_name' => 'Buyer',
        'net' => 100,
        'vat' => 23,
        'gross' => 123,
        'currency' => 'PLN',
        'xml' => '<Faktura><Fa><KodWaluty>PLN</KodWaluty><P_1>2026-11-20</P_1><P_2>XML-SALE-7</P_2>'
            .'<FaWiersz><NrWierszaFa>1</NrWierszaFa><P_7>Hosting Pro</P_7><P_8A>szt.</P_8A><P_8B>2</P_8B>'
            .'<P_9A>50.00</P_9A><P_11>100.00</P_11><P_11Vat>23.00</P_11Vat><P_12>23</P_12></FaWiersz>'
            .'</Fa></Faktura>',
        'imported_at' => now(),
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.imported.show', $imported))
        ->assertOk()
        ->assertSee('XML-SALE-7')
        ->assertSee(__('messages.ksef.invoice_items'))
        ->assertSee('Hosting Pro')
        ->assertSee('23,00')
        ->assertSee(__('messages.ksef.xml'));

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.imported.xml', $imported))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml')
        ->assertSee('<Faktura>', false);
});

it('lists a pending or failed submission on the sent tab so it can be resent', function () {
    $admin = Admin::factory()->create();
    $client = Client::factory()->create();
    $pending = Invoice::factory()->create(['client_id' => $client->id, 'total' => 10, 'invoice_num' => 'KSEF-PENDING-1']);
    $failed = Invoice::factory()->create(['client_id' => $client->id, 'total' => 10, 'invoice_num' => 'KSEF-FAILED-1']);
    $old = Invoice::factory()->create(['client_id' => $client->id, 'total' => 10, 'invoice_num' => 'KSEF-OLD-1']);

    KsefInvoice::create(['invoice_id' => $pending->id, 'status' => 'pending']);
    $error = KsefInvoice::create(['invoice_id' => $failed->id, 'status' => 'error', 'error_message' => 'timeout']);
    $previous = KsefInvoice::create(['invoice_id' => $old->id, 'status' => 'error']);
    $previous->forceFill(['created_at' => now()->subMonthsNoOverflow(2)])->save();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index'))
        ->assertOk()
        ->assertSee('KSEF-PENDING-1')
        ->assertSee('KSEF-FAILED-1')
        ->assertSee(route('admin.ksef.resend', $error), false)
        ->assertDontSee('KSEF-OLD-1');
});

it('resolves certificates per environment while keeping one shared NIP', function () {
    AddonSetting::where('addon', 'ksef')->delete();
    AddonSetting::setSetting('ksef', 'nip', 'PL6482409327');
    AddonSetting::setSetting('ksef', 'environment', 'integration');
    AddonSetting::setSetting('ksef', 'integration_private_key', 'int-key');
    AddonSetting::setSetting('ksef', 'integration_certificate', 'int-cert');
    AddonSetting::setSetting('ksef', 'prod_private_key', 'prod-key');
    AddonSetting::setSetting('ksef', 'prod_private_key_passphrase', 'prod-pass');
    AddonSetting::setSetting('ksef', 'prod_certificate', 'prod-cert');

    $integration = KsefSettings::resolve();
    expect($integration['nip'])->toBe('6482409327')
        ->and($integration['private_key'])->toBe('int-key')
        ->and($integration['certificate'])->toBe('int-cert')
        ->and($integration['endpoint'])->toContain('api-test.ksef.mf.gov.pl');

    AddonSetting::setSetting('ksef', 'environment', 'prod');
    $prod = KsefSettings::resolve();
    expect($prod['nip'])->toBe('6482409327')
        ->and($prod['private_key'])->toBe('prod-key')
        ->and($prod['private_key_passphrase'])->toBe('prod-pass')
        ->and($prod['certificate'])->toBe('prod-cert')
        ->and($prod['endpoint'])->toContain('api.ksef.mf.gov.pl');
});

it('falls back to legacy credentials until per-environment credentials exist', function () {
    AddonSetting::where('addon', 'ksef')->delete();
    AddonSetting::setSetting('ksef', 'nip', '6482409327');
    AddonSetting::setSetting('ksef', 'environment', 'prod');
    AddonSetting::setSetting('ksef', 'private_key', 'legacy-key');
    AddonSetting::setSetting('ksef', 'certificate', 'legacy-cert');

    expect(KsefSettings::resolve()['private_key'])->toBe('legacy-key');

    AddonSetting::setSetting('ksef', 'prod_private_key', 'prod-key');
    AddonSetting::setSetting('ksef', 'prod_certificate', 'prod-cert');

    expect(KsefSettings::resolve()['private_key'])->toBe('prod-key');
});

it('keeps legacy credentials for the selected environment when another environment has its own', function () {
    AddonSetting::where('addon', 'ksef')->delete();
    AddonSetting::setSetting('ksef', 'nip', '6482409327');
    AddonSetting::setSetting('ksef', 'environment', 'prod');
    AddonSetting::setSetting('ksef', 'private_key', 'legacy-key');
    AddonSetting::setSetting('ksef', 'certificate', 'legacy-cert');
    AddonSetting::setSetting('ksef', 'demo_private_key', 'demo-key');
    AddonSetting::setSetting('ksef', 'demo_certificate', 'demo-cert');

    $prod = KsefSettings::resolve();
    expect($prod['environment'])->toBe('prod')
        ->and($prod['private_key'])->toBe('legacy-key')
        ->and($prod['certificate'])->toBe('legacy-cert');

    AddonSetting::setSetting('ksef', 'environment', 'demo');
    $demo = KsefSettings::resolve();
    expect($demo['environment'])->toBe('demo')
        ->and($demo['private_key'])->toBe('demo-key')
        ->and($demo['certificate'])->toBe('demo-cert');
});

it('keeps both KSeF migrations safe to run again', function () {
    foreach ([
        '2026_12_17_000001_add_environment_to_ksef_import_tables.php',
        '2026_12_17_000002_add_last_activity_to_ksef_import_runs.php',
    ] as $file) {
        $migration = require database_path('migrations/'.$file);
        $migration->up();
    }

    expect(\Illuminate\Support\Facades\Schema::hasColumn('ksef_imported_invoices', 'environment'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('ksef_import_runs', 'environment'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('ksef_import_runs', 'last_activity_at'))->toBeTrue();
});

it('requests subsequent KSeF metadata pages by page index, not item offset', function () {
    ksefImportConfigured();

    $pagesSeen = [];
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject, $from, $to, $dateType, $pageOffset) use (&$pagesSeen) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }

        $pagesSeen[] = $pageOffset;

        if ($pageOffset === 0) {
            return ['invoices' => array_map(fn ($i) => [
                'ksefNumber' => sprintf('1111111111-20261120-%04d-01', $i),
                'invoiceNumber' => 'PAGE-'.$i,
                'issueDate' => '2026-11-20',
                'seller' => ['nip' => '6482409327', 'name' => 'Us'],
                'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
                'netAmount' => 100,
                'vatAmount' => 23,
                'grossAmount' => 123,
                'currency' => 'PLN',
            ], range(1, 100))];
        }

        if ($pageOffset === 1) {
            return ['invoices' => [[
                'ksefNumber' => '1111111111-20261120-0101-01',
                'invoiceNumber' => 'PAGE-101',
                'issueDate' => '2026-11-20',
                'seller' => ['nip' => '6482409327', 'name' => 'Us'],
                'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
                'netAmount' => 10,
                'vatAmount' => 2.3,
                'grossAmount' => 12.3,
                'currency' => 'PLN',
            ]]];
        }

        return ['invoices' => []];
    });
    $client->shouldReceive('downloadInvoice')->andReturn('<Faktura><P_2>PAGE</P_2></Faktura>');

    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect($pagesSeen)->toBe([0, 1])
        ->and($result['status'])->toBe('ok')
        ->and($result['fetched'])->toBe(101)
        ->and(KsefImportedInvoice::count())->toBe(101);
});

it('does not download XML again for an already imported invoice', function () {
    ksefImportConfigured();

    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '1111111111-20261120-ABC-01',
        'direction' => 'sales',
        'invoice_number' => 'XML-ALREADY-1',
        'issue_date' => '2026-11-20',
        'seller_nip' => '6482409327',
        'xml' => '<Faktura><P_2>XML-ALREADY-1</P_2></Faktura>',
        'imported_at' => now(),
    ]);

    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->twice()->andReturnUsing(function ($token, $endpoint, $subject) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }

        return ['invoices' => [[
            'ksefNumber' => '1111111111-20261120-ABC-01',
            'invoiceNumber' => 'XML-ALREADY-1',
            'issueDate' => '2026-11-20',
            'seller' => ['nip' => '6482409327', 'name' => 'Us'],
            'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->never();

    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect($result['status'])->toBe('ok')
        ->and($result['updated'])->toBe(1)
        ->and(KsefImportedInvoice::where('ksef_number', '1111111111-20261120-ABC-01')->value('xml'))
        ->toBe('<Faktura><P_2>XML-ALREADY-1</P_2></Faktura>');
});

it('uses the last partial run as the incremental import anchor', function () {
    ksefImportConfigured();

    KsefImportRun::create([
        'environment' => 'integration',
        'started_at' => now()->subDay(),
        'finished_at' => now()->subDay(),
        'status' => 'partial',
        'date_type' => 'Issue',
        'from_date' => '2026-01-01 00:00:00',
        'to_date' => '2026-11-20 00:00:00',
    ]);

    $captured = null;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject, $from, $to, $dateType) use (&$captured) {
        $captured ??= ['dateType' => $dateType, 'from' => $from];

        return ['invoices' => []];
    });

    app()->instance(KsefClient::class, $client);

    app(KsefInvoiceImporter::class)->import();

    expect($captured['dateType'])->toBe('PermanentStorage')
        ->and(Carbon::parse($captured['from'])->toDateString())->toBe('2026-11-19');
});

it('groups imported invoices by year and month with monthly totals', function () {
    $admin = Admin::factory()->create();

    foreach ([
        ['ksef_number' => '3333333333-20261120-GHI-03', 'invoice_number' => 'NOV-1', 'issue_date' => '2026-11-20', 'gross' => 123],
        ['ksef_number' => '3333333333-20261121-GHI-04', 'invoice_number' => 'NOV-2', 'issue_date' => '2026-11-21', 'gross' => 77],
        ['ksef_number' => '3333333333-20261005-GHI-05', 'invoice_number' => 'OCT-1', 'issue_date' => '2026-10-05', 'gross' => 50],
    ] as $row) {
        KsefImportedInvoice::create($row + [
            'environment' => 'integration',
            'direction' => 'cost',
            'seller_name' => 'Cost seller',
            'buyer_nip' => '6482409327',
            'net' => 100,
            'vat' => 23,
            'gross' => $row['gross'],
            'currency' => 'PLN',
            'imported_at' => now(),
        ]);
    }

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index', ['tab' => 'costs', 'year' => 2026, 'month' => 0]))
        ->assertOk()
        ->assertSee(__('messages.ksef.month_11').' 2026')
        ->assertSee(__('messages.ksef.month_10').' 2026')
        ->assertSee('NOV-1')
        ->assertSee('NOV-2')
        ->assertSee('OCT-1')
        ->assertSeeText(__('messages.ksef.invoices_count', ['count' => 2]));
});

it('keeps import cursors and imported invoices separated per environment', function () {
    ksefImportConfigured();

    KsefImportRun::create([
        'environment' => 'integration',
        'started_at' => now()->subHour(),
        'finished_at' => now()->subMinutes(50),
        'status' => 'ok',
        'date_type' => 'Issue',
        'from_date' => '2026-01-01 00:00:00',
        'to_date' => now()->subMinutes(50),
    ]);
    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '1111111111-20261120-INT-01',
        'direction' => 'sales',
        'invoice_number' => 'TEST-INT-1',
        'issue_date' => '2026-11-20',
        'seller_nip' => '6482409327',
        'imported_at' => now(),
    ]);

    AddonSetting::setSetting('ksef', 'environment', 'prod');

    $captured = null;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject, $from, $to, $dateType) use (&$captured) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }
        $captured ??= ['dateType' => $dateType, 'from' => $from];

        return ['invoices' => [[
            'ksefNumber' => '2222222222-20261217-PRO-01',
            'invoiceNumber' => 'PROD-1',
            'issueDate' => '2026-12-17',
            'seller' => ['nip' => '6482409327', 'name' => 'Us'],
            'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->once()->andReturn('<Faktura><P_2>PROD-1</P_2></Faktura>');

    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import();

    expect($captured['dateType'])->toBe('Issue')
        ->and(Carbon::parse($captured['from'])->toDateString())->toBe(now()->startOfYear()->toDateString())
        ->and($result['created'])->toBe(1)
        ->and(KsefImportedInvoice::where('environment', 'prod')->count())->toBe(1)
        ->and(KsefImportedInvoice::where('environment', 'integration')->count())->toBe(1)
        ->and(KsefImportRun::where('environment', 'prod')->count())->toBe(1);
});

it('reads FA(3) line items whose gross unit price is in P_9B', function () {
    $xml = '<Faktura><Fa><KodWaluty>PLN</KodWaluty><P_1>2026-02-17</P_1><P_2>FA3-1</P_2>'
        .'<P_13_1>55.68</P_13_1><P_14_1>12.81</P_14_1><P_15>68.49</P_15>'
        .'<FaWiersz><NrWierszaFa>1</NrWierszaFa><P_7>Przedłużka</P_7><P_8A>szt</P_8A><P_8B>1.0000</P_8B><P_9B>14.9900</P_9B><P_12>23</P_12></FaWiersz>'
        .'<FaWiersz><NrWierszaFa>2</NrWierszaFa><P_7>Pojemnik</P_7><P_8A>szt</P_8A><P_8B>1.0000</P_8B><P_9B>53.5000</P_9B><P_12>23</P_12></FaWiersz>'
        .'</Fa></Faktura>';

    $doc = ImportedInvoiceXml::parse($xml);

    expect($doc['items'])->toHaveCount(2)
        ->and($doc['items'][0]['name'])->toBe('Przedłużka')
        ->and($doc['items'][0]['quantity'])->toBe(1.0)
        ->and($doc['items'][0]['unit_price'])->toBe(12.19)
        ->and($doc['items'][0]['net'])->toBe(12.19)
        ->and($doc['items'][0]['vat'])->toBe(2.8)
        ->and($doc['items'][0]['gross'])->toBe(14.99)
        ->and($doc['items'][1]['unit_price'])->toBe(43.5)
        ->and($doc['totals'])->toBe(['net' => 55.68, 'vat' => 12.81, 'gross' => 68.49]);
});


it('returns immediately when a KSeF background import is already running', function () {
    \Illuminate\Support\Facades\Cache::put(KsefImportLauncher::RUNNING_KEY, '1', 60);

    $result = app(KsefImportLauncher::class)->start();

    expect($result['started'])->toBeFalse()
        ->and($result['message'])->toBe(__('messages.ksef.import_already_running'));
});


it('refreshes the KSeF token when a download returns 401', function () {
    ksefImportConfigured();

    $downloadCalls = 0;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->twice()->andReturn('token-1', 'token-2');
    $client->shouldReceive('queryInvoiceMetadata')->twice()->andReturnUsing(function ($token, $endpoint, $subject) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }

        return ['invoices' => [[
            'ksefNumber' => '1111111111-20261120-TOK-01',
            'invoiceNumber' => 'TOKEN-1',
            'issueDate' => '2026-11-20',
            'seller' => ['nip' => '6482409327', 'name' => 'Us'],
            'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->twice()->andReturnUsing(function ($token) use (&$downloadCalls) {
        $downloadCalls++;
        if ($downloadCalls === 1) {
            expect($token)->toBe('token-1');
            throw new RequestException(new Response(new \GuzzleHttp\Psr7\Response(401)));
        }
        expect($token)->toBe('token-2');

        return '<Faktura><P_2>TOKEN-1</P_2></Faktura>';
    });

    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect($result['status'])->toBe('ok')
        ->and($result['errors'])->toBe(0)
        ->and(KsefImportedInvoice::where('ksef_number', '1111111111-20261120-TOK-01')->value('xml'))
        ->toContain('TOKEN-1');
});

it('resumes from already imported invoices instead of re-downloading the whole year', function () {
    ksefImportConfigured();

    KsefImportedInvoice::create([
        'environment' => 'integration',
        'ksef_number' => '1111111111-20260620-RES-01',
        'direction' => 'cost',
        'invoice_number' => 'RES-1',
        'issue_date' => '2026-06-20',
        'permanent_storage_date' => '2026-06-25',
        'seller_nip' => '5261040828',
        'buyer_nip' => '6482409327',
        'imported_at' => now(),
    ]);

    $captured = null;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject, $from, $to, $dateType) use (&$captured) {
        if ($subject === 'Subject2') {
            $captured ??= ['from' => $from, 'dateType' => $dateType];
        }

        return ['invoices' => []];
    });

    app()->instance(KsefClient::class, $client);

    app(KsefInvoiceImporter::class)->import();

    expect($captured['dateType'])->toBe('PermanentStorage')
        ->and(Carbon::parse($captured['from'])->toDateString())->toBe('2026-06-24');
});


it('fetches the costs from the start of the year when the first import failed after the sales', function () {
    ksefImportConfigured();

    $failing = true;
    $captured = [];
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->andReturn('token');
    $client->shouldReceive('downloadInvoice')->andReturn('<Faktura><P_2>FV-1</P_2></Faktura>');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject, $from, $to, $dateType) use (&$failing, &$captured) {
        if ($failing && $subject === 'Subject2') {
            throw new RuntimeException('KSeF is not available');
        }
        if (! $failing) {
            $captured[$subject] ??= [Carbon::parse($from)->toDateString(), $dateType];
        }

        return ['invoices' => $subject === 'Subject2' ? [] : [[
            'ksefNumber' => '1111111111-20261120-CUR-01',
            'invoiceNumber' => 'FV-1',
            'issueDate' => now()->toDateString(),
            'permanentStorageDate' => now()->toIso8601String(),
            'seller' => ['nip' => '6482409327', 'name' => 'Us'],
            'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
            'netAmount' => 100, 'vatAmount' => 23, 'grossAmount' => 123, 'currency' => 'PLN',
        ]]];
    });

    app()->instance(KsefClient::class, $client);

    expect(app(KsefInvoiceImporter::class)->import()['status'])->toBe('error');
    $failing = false;
    expect(app(KsefInvoiceImporter::class)->import()['status'])->toBe('ok');

    expect($captured['Subject1'])->toBe([now()->subDay()->toDateString(), 'PermanentStorage'])
        ->and($captured['Subject2'])->toBe([now()->startOfYear()->toDateString(), 'Issue']);
});

it('aborts the import when KSeF rate limits a download instead of retrying every invoice', function () {
    ksefImportConfigured();

    $downloads = 0;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->once()->andReturnUsing(function ($token, $endpoint, $subject) {
        if ($subject !== 'Subject1') {
            return ['invoices' => []];
        }

        return ['invoices' => [
            [
                'ksefNumber' => '1111111111-20261120-RL1-01',
                'invoiceNumber' => 'RL-1',
                'issueDate' => '2026-11-20',
                'seller' => ['nip' => '6482409327', 'name' => 'Us'],
                'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
                'netAmount' => 100, 'vatAmount' => 23, 'grossAmount' => 123, 'currency' => 'PLN',
            ],
            [
                'ksefNumber' => '1111111111-20261120-RL2-02',
                'invoiceNumber' => 'RL-2',
                'issueDate' => '2026-11-20',
                'seller' => ['nip' => '6482409327', 'name' => 'Us'],
                'buyer' => ['nip' => '5261040828', 'name' => 'Buyer'],
                'netAmount' => 100, 'vatAmount' => 23, 'grossAmount' => 123, 'currency' => 'PLN',
            ],
        ]];
    });
    $client->shouldReceive('downloadInvoice')->once()->andReturnUsing(function () use (&$downloads) {
        $downloads++;

        throw new RateLimitedException('Rate limited', 300);
    });

    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect($downloads)->toBe(1)
        ->and($result['status'])->toBe('error')
        ->and(KsefImportRun::where('status', 'running')->count())->toBe(0);
});


it('reads advance invoice FA(3) lines with gross value in P_11A and zero P_15', function () {
    $xml = '<Faktura><Fa><KodWaluty>PLN</KodWaluty><P_1>2026-08-06</P_1><P_2>ZAL-1</P_2><P_15>0.00</P_15>'
        .'<FaWiersz><NrWierszaFa>1</NrWierszaFa><P_7>Miara zwijana</P_7><P_8A>szt</P_8A><P_8B>1.0000</P_8B>'
        .'<P_9B>35.0000</P_9B><P_11A>35.00</P_11A><P_12>23</P_12></FaWiersz>'
        .'</Fa></Faktura>';

    $doc = ImportedInvoiceXml::parse($xml);

    expect($doc['items'])->toHaveCount(1)
        ->and($doc['items'][0]['net'])->toBe(28.46)
        ->and($doc['items'][0]['vat'])->toBe(6.55)
        ->and($doc['items'][0]['gross'])->toBe(35.0)
        ->and($doc['totals'])->toBe(['net' => 28.46, 'vat' => 6.55, 'gross' => 35.0]);
});
