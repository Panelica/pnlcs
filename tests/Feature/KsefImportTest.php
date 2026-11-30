<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\KsefImportedInvoice;
use App\Models\KsefInvoice;
use Carbon\Carbon;
use Modules\Ksef\KsefClient;
use Modules\Ksef\KsefInvoiceImporter;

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
    $client->shouldReceive('downloadInvoice')->times(4)->andReturn('<Faktura><P_1>2026-11-20</P_1><P_2>FV-1</P_2></Faktura>');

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
        'ksef_number' => '3333333333-20260101-GHI-03',
        'direction' => 'sales',
        'invoice_number' => 'SALE-1',
        'issue_date' => now()->toDateString(),
        'seller_nip' => '6482409327',
        'buyer_name' => 'Sales buyer',
        'imported_at' => now(),
    ]);
    KsefImportedInvoice::create([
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
    $client->shouldReceive('downloadInvoice')->twice()->andReturn('<Faktura><P_1>2026-11-20</P_1><P_2>SELF-1</P_2></Faktura>');

    app()->instance(KsefClient::class, $client);
    app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-11-01'));

    expect(KsefImportedInvoice::where('direction', 'cost')->count())->toBe(0)
        ->and(KsefImportedInvoice::where('direction', 'sales')->count())->toBe(1);
});

it('opens an imported invoice and downloads its XML', function () {
    $admin = Admin::factory()->create();
    $imported = KsefImportedInvoice::create([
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
        'xml' => '<Faktura><P_2>XML-SALE-7</P_2></Faktura>',
        'imported_at' => now(),
    ]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.imported.show', $imported))
        ->assertOk()
        ->assertSee('XML-SALE-7')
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
