<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\KsefImportedInvoice;
use App\Models\KsefImportRun;
use App\Models\KsefInvoice;
use App\Models\Setting;
use App\Services\AddonManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Modules\Ksef\Jobs\SubmitInvoiceJob;
use Modules\Ksef\KsefClient;
use Modules\Ksef\KsefInvoiceImporter;
use Modules\Ksef\KsefService;
use Modules\Ksef\KsefSettings;

/*
 * The KSeF sending mode: all invoices, companies only, or do not send
 * (eligible invoices wait on the list for manual sending or deletion; the
 * KSeF import still runs).
 */

beforeEach(function () {
    AddonSetting::where('addon', 'ksef')->delete();
    KsefImportRun::query()->delete();
    KsefImportedInvoice::query()->delete();
    KsefInvoice::query()->delete();
    Setting::set('addon_ksef_active', '0');
});

function ksefSendModeConfigure(string $mode = 'all'): void
{
    AddonSetting::setSetting('ksef', 'nip', '6482409327');
    AddonSetting::setSetting('ksef', 'environment', 'integration');
    AddonSetting::setSetting('ksef', 'private_key', 'test-key');
    AddonSetting::setSetting('ksef', 'certificate', 'test-cert');
    AddonSetting::setSetting('ksef', 'send_mode', $mode);
    Setting::set('addon_ksef_active', '1');
}

function ksefSendModeInvoice(string $clientType = 'company'): Invoice
{
    $client = Client::factory()->create(['client_type' => $clientType]);

    return Invoice::factory()->create([
        'client_id' => $client->id,
        'status' => 'paid',
        'type' => 'vat',
        'subtotal' => 100,
        'total' => 100,
    ]);
}

function ksefSendModeAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

it('offers three send modes and defaults to every invoice', function () {
    $settings = KsefSettings::resolve();
    $field = collect(KsefSettings::fields())->firstWhere('name', 'send_mode');

    expect($settings['send_mode'])->toBe('all')
        ->and($field)->not->toBeNull()
        ->and($field['type'])->toBe('select')
        ->and(array_keys($field['options']))->toBe(['all', 'business', 'never']);

    AddonSetting::setSetting('ksef', 'send_mode', 'never');
    expect(KsefSettings::resolve()['send_mode'])->toBe('never');

    AddonSetting::setSetting('ksef', 'send_mode', 'unknown');
    expect(KsefSettings::resolve()['send_mode'])->toBe('all');
});

it('queues every eligible invoice automatically in all mode', function () {
    Bus::fake();
    ksefSendModeConfigure('all');
    $service = app(KsefService::class);

    expect($service->queueForInvoice(ksefSendModeInvoice('company')))->not->toBeNull()
        ->and($service->queueForInvoice(ksefSendModeInvoice('individual')))->not->toBeNull();

    expect(KsefInvoice::count())->toBe(2);
    Bus::assertDispatchedTimes(SubmitInvoiceJob::class, 2);
});

it('queues only company invoices automatically in business mode', function () {
    Bus::fake();
    ksefSendModeConfigure('business');
    $service = app(KsefService::class);

    expect($service->queueForInvoice(ksefSendModeInvoice('company')))->not->toBeNull()
        ->and($service->queueForInvoice(ksefSendModeInvoice('individual')))->toBeNull();

    expect(KsefInvoice::count())->toBe(1);
    Bus::assertDispatchedTimes(SubmitInvoiceJob::class, 1);
});

it('holds eligible invoices pending without a job in never mode', function () {
    Bus::fake();
    ksefSendModeConfigure('never');
    $service = app(KsefService::class);

    $company = $service->queueForInvoice(ksefSendModeInvoice('company'));
    $individual = $service->queueForInvoice(ksefSendModeInvoice('individual'));

    expect($company)->not->toBeNull()
        ->and($individual)->not->toBeNull()
        ->and($company->status)->toBe('pending')
        ->and($individual->status)->toBe('pending')
        ->and((int) $company->attempts)->toBe(0)
        ->and((int) $individual->attempts)->toBe(0);
    Bus::assertNotDispatched(SubmitInvoiceJob::class);
});

it('still imports purchase invoices in never mode', function () {
    ksefSendModeConfigure('never');
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('authenticate')->once()->andReturn('token');
    $client->shouldReceive('queryInvoiceMetadata')->andReturnUsing(function ($token, $endpoint, $subject) {
        if ($subject !== 'Subject2') {
            return ['invoices' => []];
        }

        return ['invoices' => [[
            'ksefNumber' => '2222222222-20261201-COST-01',
            'invoiceNumber' => 'COST-1',
            'issueDate' => '2026-12-01',
            'seller' => ['nip' => '5261040828', 'name' => 'Supplier'],
            'buyer' => ['nip' => '6482409327', 'name' => 'Us'],
            'netAmount' => 100,
            'vatAmount' => 23,
            'grossAmount' => 123,
            'currency' => 'PLN',
        ]]];
    });
    $client->shouldReceive('downloadInvoice')->once()->andReturn('<Faktura><P_2>COST-1</P_2></Faktura>');
    app()->instance(KsefClient::class, $client);

    $result = app(KsefInvoiceImporter::class)->import(Carbon::parse('2026-12-01'));

    expect($result['status'])->toBe('ok')
        ->and(KsefImportedInvoice::where('direction', 'cost')->count())->toBe(1);
});

it('sends an automatic job only when the mode allows it, and lets a manual send override never', function () {
    ksefSendModeConfigure('never');
    Mail::fake();
    $invoice = ksefSendModeInvoice('company');
    $record = KsefInvoice::create(['invoice_id' => $invoice->id, 'status' => 'pending']);

    $calls = 0;
    $client = Mockery::mock(KsefClient::class);
    $client->shouldReceive('submit')->andReturnUsing(function () use (&$calls) {
        $calls++;

        return [
            'success' => true,
            'status' => 'accepted',
            'accepted' => true,
            'ksef_number' => '1234567890-20261230-ABC-01',
            'sent_at' => now()->toDateTimeString(),
            'message' => 'ok',
        ];
    });
    $service = new KsefService($client, app(AddonManager::class));

    expect($service->send($record, false)['success'])->toBeFalse()
        ->and($calls)->toBe(0)
        ->and((int) $record->fresh()->attempts)->toBe(0)
        ->and($record->fresh()->status)->toBe('pending');

    expect($service->send($record, true)['success'])->toBeTrue()
        ->and($calls)->toBe(1)
        ->and($record->fresh()->status)->toBe('accepted');
});

it('lets a waiting record be resent manually in never mode', function () {
    Bus::fake();
    ksefSendModeConfigure('never');
    $invoice = ksefSendModeInvoice('company');
    $record = KsefInvoice::create(['invoice_id' => $invoice->id, 'status' => 'pending']);

    $this->actingAs(ksefSendModeAdmin(), 'admin')
        ->post(route('admin.ksef.resend', $record))
        ->assertRedirect()
        ->assertSessionHas('success');

    Bus::assertDispatched(SubmitInvoiceJob::class, fn (SubmitInvoiceJob $job) => $job->ksefInvoiceId === $record->id && $job->manual === true);
});

it('refuses a manual send for a consumer invoice in business mode', function () {
    Bus::fake();
    ksefSendModeConfigure('business');
    $invoice = ksefSendModeInvoice('individual');
    $record = KsefInvoice::create(['invoice_id' => $invoice->id, 'status' => 'error']);

    $this->actingAs(ksefSendModeAdmin(), 'admin')
        ->post(route('admin.ksef.resend', $record))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($record->fresh()->status)->toBe('error');
    Bus::assertNotDispatched(SubmitInvoiceJob::class);
});

it('removes a waiting record from the KSeF list and keeps the invoice', function () {
    ksefSendModeConfigure('never');
    $invoice = ksefSendModeInvoice('company');
    $record = KsefInvoice::create(['invoice_id' => $invoice->id, 'status' => 'pending']);
    $admin = ksefSendModeAdmin();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.ksef.index'))
        ->assertOk()
        ->assertSee(route('admin.ksef.destroy', $record), false);

    $this->actingAs($admin, 'admin')
        ->delete(route('admin.ksef.destroy', $record))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(KsefInvoice::find($record->id))->toBeNull()
        ->and(Invoice::find($invoice->id))->not->toBeNull();
});

it('does not remove a sent or accepted record from the KSeF list', function () {
    ksefSendModeConfigure('all');
    $invoice = ksefSendModeInvoice('company');
    $record = KsefInvoice::create(['invoice_id' => $invoice->id, 'status' => 'accepted', 'ksef_number' => '1234567890-20261230-ABC-01']);

    $this->actingAs(ksefSendModeAdmin(), 'admin')
        ->delete(route('admin.ksef.destroy', $record))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(KsefInvoice::find($record->id))->not->toBeNull();
});

/*
 * The update path: a shop that configured KSeF before this setting existed has
 * no send_mode row at all, and every release until now submitted every paid
 * VAT invoice, consumers included. Installing this version must not change
 * that by itself, so the unset default is "all" and this test is the guard.
 */
it('keeps sending consumer invoices when no send mode was ever saved', function () {
    Bus::fake();
    AddonSetting::setSetting('ksef', 'nip', '6482409327');
    AddonSetting::setSetting('ksef', 'environment', 'integration');
    AddonSetting::setSetting('ksef', 'private_key', 'test-key');
    AddonSetting::setSetting('ksef', 'certificate', 'test-cert');
    Setting::set('addon_ksef_active', '1');

    expect(AddonSetting::where('addon', 'ksef')->where('setting', 'send_mode')->exists())->toBeFalse();

    $service = app(KsefService::class);
    $record = $service->queueForInvoice(ksefSendModeInvoice('individual'));

    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('pending');
    Bus::assertDispatchedTimes(SubmitInvoiceJob::class, 1);
});
