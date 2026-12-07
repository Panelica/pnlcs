<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Services\EuVatRates;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * pnlcs:tax-rates-update keeps the standard VAT rate of the EU countries in
 * the tax rules as the European Commission publishes it: the rules a shop was
 * installed with go stale (Romania 19% → 21%, Estonia 22% → 24%), and a
 * consumer abroad is then charged the wrong tax.
 */

/** A TEDB answer with one standard result per [country, rate, comment]. */
function truTedb(array $results): string
{
    $xml = '';
    foreach ($results as [$country, $rate, $kind]) {
        $xml .= "<vatRateResults><memberState>{$country}</memberState><type>{$kind}</type>"
            .'<rate><type>'.($kind === 'STANDARD' ? 'DEFAULT' : 'REDUCED_RATE')."</type><value>{$rate}</value></rate>"
            .'<situationOn>2026-07-01+02:00</situationOn></vatRateResults>';
    }

    return '<env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Header/><env:Body>'
        .'<ns0:retrieveVatRatesRespMsg xmlns="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService:types" xmlns:ns0="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService">'
        .'<additionalInformation/>'.$xml.'</ns0:retrieveVatRatesRespMsg></env:Body></env:Envelope>';
}

function truSetup(): void
{
    TaxRule::query()->delete();
    Setting::set('Country', 'IT', 'general');
    Setting::set('Email', 'staff@example.test', 'general');
    Setting::set('TaxRatesAutoUpdate', '1', 'general');
    foreach (['IT' => 22, 'RO' => 19, 'DE' => 19, 'CH' => 8.1] as $country => $rate) {
        TaxRule::create(['country' => $country, 'state' => '', 'name' => "VAT {$rate}%", 'tax_rate' => $rate, 'is_default' => true]);
    }
}

function truRate(string $country): ?float
{
    $rule = TaxRule::where('country', $country)->where('state', '')->where('is_default', true)->first();

    return $rule ? (float) $rule->tax_rate : null;
}

test('the published standard rates are written on the EU countries default rules', function () {
    Mail::fake();
    truSetup();
    TaxRule::create(['country' => 'RO', 'state' => '', 'name' => 'VAT 9%', 'tax_rate' => 9, 'is_default' => false]);
    Http::fake([EuVatRates::TEDB_URL => Http::response(truTedb([
        ['RO', '21.0', 'STANDARD'],
        ['RO', '11.0', 'REDUCED'],
        ['DE', '19.0', 'STANDARD'],
        ['EL', '24.0', 'STANDARD'],
        ['ES', '7.0', 'STANDARD'],
        ['ES', '21.0', 'STANDARD'],
        ['IT', '22.0', 'STANDARD'],
    ]))]);

    $this->artisan('pnlcs:tax-rates-update')->assertExitCode(0);

    expect(truRate('RO'))->toBe(21.0)
        ->and(TaxRule::where('country', 'RO')->where('is_default', true)->value('name'))->toBe('VAT 21%')
        ->and((float) TaxRule::where('country', 'RO')->where('is_default', false)->value('tax_rate'))->toBe(9.0)
        ->and(truRate('DE'))->toBe(19.0)
        ->and(truRate('GR'))->toBe(24.0)
        ->and(truRate('ES'))->toBe(21.0)
        ->and(truRate('CH'))->toBe(8.1)
        ->and(TaxRule::where('country', 'EL')->exists())->toBeFalse()
        ->and(Setting::get('TaxRatesSource'))->toBe('European Commission (TEDB)');
});

test('the shop own country is reported to staff and never changed', function () {
    truSetup();
    $mails = [];
    Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $text) use (&$mails) {
        $mails[] = $text;
    });
    Http::fake([EuVatRates::TEDB_URL => Http::response(truTedb([['IT', '23.0', 'STANDARD'], ['DE', '19.0', 'STANDARD'], ['RO', '19.0', 'STANDARD']]))]);

    $this->artisan('pnlcs:tax-rates-update')->assertExitCode(0);
    $this->artisan('pnlcs:tax-rates-update')->assertExitCode(0);

    expect(truRate('IT'))->toBe(22.0)
        ->and($mails)->toHaveCount(1)
        ->and($mails[0])->toContain('NOT changed - IT')->toContain('22%')->toContain('23%');
});

test('the public list answers when the Commission does not, with the rate in force today', function () {
    Mail::fake();
    truSetup();
    $this->travelTo('2026-12-02 05:20:00');
    Http::fake([
        EuVatRates::TEDB_URL => Http::response('down', 500),
        EuVatRates::LIST_URL => Http::response(['items' => [
            'RO' => [
                ['effective_from' => '2027-01-01', 'rates' => ['standard' => 23]],
                ['effective_from' => '2025-08-01', 'rates' => ['standard' => 21]],
                ['effective_from' => '0000-01-01', 'rates' => ['standard' => 19]],
            ],
            'DE' => [['effective_from' => '2021-01-01', 'rates' => ['standard' => 19, 'reduced' => 7]]],
            'GB' => [['effective_from' => '2011-01-04', 'rates' => ['standard' => 20]]],
        ]]),
    ]);

    $this->artisan('pnlcs:tax-rates-update')->assertExitCode(0);

    expect(truRate('RO'))->toBe(21.0)
        ->and(truRate('GB'))->toBeNull()
        ->and(Setting::get('TaxRatesSource'))->toBe('ibericode/vat-rates');
});

test('nothing is written when it is switched off, on a dry run, or when the numbers are not believable', function (string $switch, array $options, string $rate, int $exit) {
    Mail::fake();
    truSetup();
    Setting::set('TaxRatesAutoUpdate', $switch, 'general');
    Http::fake([
        EuVatRates::TEDB_URL => Http::response(truTedb([['RO', $rate, 'STANDARD']])),
        EuVatRates::LIST_URL => Http::response('down', 500),
    ]);

    $this->artisan('pnlcs:tax-rates-update', $options)->assertExitCode($exit);

    expect(truRate('RO'))->toBe(19.0);
})->with([
    'switched off' => ['0', [], '21.0', 0],
    'dry run' => ['1', ['--dry-run' => true], '21.0', 0],
    'a rate of zero' => ['1', [], '0.0', 1],
    'a rate out of range' => ['1', [], '210.0', 1],
]);

test('force runs it while switched off', function () {
    Mail::fake();
    truSetup();
    Setting::set('TaxRatesAutoUpdate', '0', 'general');
    Http::fake([EuVatRates::TEDB_URL => Http::response(truTedb([['RO', '21.0', 'STANDARD']]))]);

    $this->artisan('pnlcs:tax-rates-update', ['--force' => true])->assertExitCode(0);

    expect(truRate('RO'))->toBe(21.0);
});

test('the tax page saves the switch', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.config.tax'))->assertOk()->assertSee('name="TaxRatesAutoUpdate"', false);
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['TaxRatesAutoUpdate' => '1'])->assertSessionHasNoErrors();

    expect(Setting::get('TaxRatesAutoUpdate'))->toBe('1');
});
