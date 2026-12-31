<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Modules\Ksef\KsefClient;
use Modules\Ksef\Support\InvoiceXmlBuilder;

/*
 * KSeF 2.0 production accepts only FA(3) since 1 February 2026. FA(2) failed
 * session open with error 21405 ("the indicated form code is not supported"),
 * so the builder and the session form code must both stay on FA(3).
 */

function fa3Invoice(float $rate = 0): Invoice
{
    $client = Client::factory()->create([
        'country' => 'PL', 'tax_id' => '6482409327', 'company_name' => 'Buyer',
        'address1' => 'ul. Kupiecka 1', 'postcode' => '00-001', 'city' => 'Warszawa',
    ]);
    $invoice = Invoice::factory()->create([
        'client_id' => $client->id, 'buyer_tax_id' => '6482409327', 'status' => 'unpaid',
        'tax_mode' => $rate > 0 ? 'exclusive' : 'none', 'tax_rate' => $rate,
        'subtotal' => 100, 'total' => 100,
        'date' => now()->toDateString(), 'due_date' => now()->addDays(7)->toDateString(),
    ]);
    InvoiceItem::create([
        'invoice_id' => $invoice->id, 'client_id' => $client->id, 'type' => 'Other',
        'description' => 'Hosting', 'qty' => 1, 'amount' => 100, 'taxed' => $rate > 0, 'tax_rate' => $rate,
    ]);

    return $invoice->fresh();
}

it('builds FA(3) XML with the current namespace and header', function () {
    $xml = (new InvoiceXmlBuilder)->build(fa3Invoice(23), '6482409327');

    expect($xml)
        ->toContain('xmlns="http://crd.gov.pl/wzor/2025/06/25/13775/"')
        ->toContain('<KodFormularza kodSystemowy="FA (3)" wersjaSchemy="1-0E">FA</KodFormularza>')
        ->toContain('<WariantFormularza>3</WariantFormularza>')
        ->toContain('<JST>2</JST>')
        ->toContain('<GV>2</GV>')
        ->toContain('<P_12>23</P_12>')
        ->not->toContain('FA (2)')
        ->not->toContain('2023/06/29/12648');
});

it('uses the FA(3) zero-rate label for a 0% line', function () {
    $xml = (new InvoiceXmlBuilder)->build(fa3Invoice(0), '6482409327');

    expect($xml)
        ->toContain('<P_13_6_1>100.00</P_13_6_1>')
        ->toContain('<P_12>0 KR</P_12>');
});

it('opens a KSeF session with the FA(3) form code', function () {
    $constant = new ReflectionClassConstant(KsefClient::class, 'SESSION_FORM_CODE');

    expect($constant->getValue())->toBe([
        'systemCode' => 'FA (3)',
        'schemaVersion' => '1-0E',
        'value' => 'FA',
    ]);
});
