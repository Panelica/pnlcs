<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Reports\ActiveServicesReport;
use Modules\Reports\TransactionsReport;

/**
 * "All payment transactions" and "All active services" stopped at 500 rows.
 *
 * Nothing on the page or in the CSV said so. Transactions are listed newest
 * first, so the payments left out were those at the start of the period.
 */
beforeEach(function () {
    $this->client = Client::factory()->create();
});

/** 520 payments of 10.00 in May, 20 a day from the 1st to the 26th. */
function mayPayments(Client $client): void
{
    $rows = [];
    for ($i = 0; $i < 520; $i++) {
        $rows[] = [
            'client_id' => $client->id,
            'gateway' => 'banktransfer',
            'date' => sprintf('2026-05-%02d', intdiv($i, 20) + 1),
            'description' => 'Payment',
            'amount_in' => 10,
            'amount_out' => 0,
            'fees' => 0,
            'rate' => 1,
        ];
    }
    DB::table('transactions')->insert($rows);
}

it('lists every transaction of the period', function () {
    mayPayments($this->client);

    $rows = (new TransactionsReport)
        ->generate(Request::create('/', 'GET', ['from' => '2026-05-01', 'to' => '2026-05-31']))['rows'];

    expect($rows)->toHaveCount(520)
        ->and(collect($rows)->sum('amount_in'))->toEqual(5200.0)
        ->and(substr((string) end($rows)->date, 0, 10))->toBe('2026-05-01');
});

it('still keeps to the chosen period', function () {
    mayPayments($this->client);

    $rows = (new TransactionsReport)
        ->generate(Request::create('/', 'GET', ['from' => '2026-05-02', 'to' => '2026-05-03']))['rows'];

    expect($rows)->toHaveCount(40);
});

it('exports every transaction to the CSV', function () {
    mayPayments($this->client);

    $csv = $this->actingAs(Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]), 'admin')
        ->get(route('admin.reports.export', (new TransactionsReport)->getSlug()).'?from=2026-05-01&to=2026-05-31')
        ->assertOk()->streamedContent();

    expect(array_filter(explode("\n", $csv)))->toHaveCount(521);
});

it('lists every active service', function () {
    $service = Service::factory()->create([
        'client_id' => $this->client->id,
        'product_id' => Product::factory()->create()->id,
        'status' => 'active',
    ]);
    $row = (array) DB::table('services')->where('id', $service->id)->first();
    unset($row['id']);
    if (array_key_exists('uuid', $row)) {
        unset($row['uuid']);
    }
    DB::table('services')->insert(array_fill(0, 519, $row));

    $rows = (new ActiveServicesReport)->generate(Request::create('/'))['rows'];

    expect($rows)->toHaveCount(520);
});
