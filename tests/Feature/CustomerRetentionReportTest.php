<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Reports\CustomerRetentionReport;

/**
 * Customer Retention divided the active accounts by all accounts. An account
 * stays active when its services end, so the rate stayed near 100% however
 * many customers left. Churn is now read per month from the services.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-18 10:30:00');
    // Rolled back with the test: the figures below are worked out by hand for
    // exactly the services each test makes.
    DB::table('services')->delete();
});

afterEach(fn () => Carbon::setTestNow());

function retentionService(Client $client, string $cycle, float $amount, string $from, ?string $until = null, ?string $status = null): Service
{
    return Service::factory()->create([
        'client_id' => $client->id,
        'billing_cycle' => $cycle,
        'amount' => $amount,
        'registration_date' => $from,
        'termination_date' => $until,
        'status' => $status ?? ($until ? 'terminated' : 'active'),
    ]);
}

/** The month's row as plain values: customers, lost, %, MRR, revenue lost, %. */
function retentionMonth(string $month): array
{
    $row = collect((new CustomerRetentionReport)->generate(Request::create('/'))['rows'])
        ->first(fn ($r) => str_starts_with($r->month, $month));

    return array_slice(array_values((array) $row), 1);
}

function retentionInvoice(Service $service, string $status): void
{
    $invoice = Invoice::factory()->create(['client_id' => $service->client_id, 'status' => $status]);
    InvoiceItem::create(['invoice_id' => $invoice->id, 'client_id' => $service->client_id, 'type' => 'Hosting', 'rel_id' => $service->id, 'description' => 'Hosting', 'amount' => $service->amount]);
}

it('works out customer and revenue churn for each month', function () {
    [$a, $b, $c, $d] = Client::factory()->count(4)->create();

    retentionService($a, 'monthly', 10, '2026-01-15', '2026-11-10');                    // 10 a month, leaves
    retentionService($b, 'annually', 120, '2026-02-01');                                // 10 a month, stays
    retentionService($b, 'quarterly', 30, '2026-03-01', '2026-11-20', 'cancelled');     // 10 a month, ends
    retentionService($c, '10months', 100, '2026-05-01');                                // 10 a month
    retentionService($d, 'monthly', 40, '2026-11-05');                                  // gained in November

    // November starts with A, B and C on 10 + 20 + 10. A leaves and B drops
    // one of two services: 1 of 3 customers, 20 of 40. D is not in the 3.
    expect(retentionMonth('2026-11'))->toBe([3, 1, '33.3', '40.00', '20.00', '50.0'])
        ->and(retentionMonth('2026-10'))->toBe([3, 0, '0.0', '40.00', '0.00', '0.0'])
        ->and(retentionMonth('2026-12'))->toBe([3, 0, '0.0', '60.00', '0.00', '0.0'])
        // B's first service starts on 1 February and its second on 1 March: gained in those months.
        ->and(retentionMonth('2026-02'))->toBe([1, 0, '0.0', '10.00', '0.00', '0.0'])
        ->and(retentionMonth('2026-03'))->toBe([2, 0, '0.0', '20.00', '0.00', '0.0'])
        // Nobody to lose yet: blank, not 0%.
        ->and(retentionMonth('2026-01'))->toBe([0, 0, '', '0.00', '0.00', '']);
});

it('shows this month so far and the twelve before it, newest first', function () {
    retentionService(Client::factory()->create(), 'monthly', 10, '2025-01-01', '2026-12-18');
    retentionService(Client::factory()->create(), 'monthly', 10, '2025-01-01', '2026-12-19');

    $months = array_column((new CustomerRetentionReport)->generate(Request::create('/'))['rows'], 'month');

    expect($months)->toHaveCount(13)
        ->and($months[0])->toBe('2026-12 (so far)')
        ->and($months[1])->toBe('2026-11')
        ->and($months[12])->toBe('2025-12')
        // Ended today counts; ending tomorrow has not happened.
        ->and(retentionMonth('2026-12'))->toBe([2, 1, '50.0', '20.00', '10.00', '50.0']);
});

it('puts a loss in the month of the end date, on its first and last day too', function () {
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01', '2026-10-01');
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01', '2026-10-31');

    expect(retentionMonth('2026-09'))->toBe([2, 0, '0.0', '20.00', '0.00', '0.0'])
        ->and(retentionMonth('2026-10'))->toBe([2, 2, '100.0', '20.00', '20.00', '100.0'])
        ->and(retentionMonth('2026-11'))->toBe([0, 0, '', '0.00', '0.00', '']);
});

it('does not call a replaced service a loss, nor net it against another customer', function () {
    [$swaps, $shrinks, $grows] = Client::factory()->count(3)->create();

    retentionService($swaps, 'monthly', 20, '2026-01-01', '2026-10-10');
    retentionService($swaps, 'monthly', 25, '2026-10-10');
    retentionService($shrinks, 'monthly', 50, '2026-01-01', '2026-10-15');
    retentionService($shrinks, 'monthly', 20, '2026-10-15');
    retentionService($grows, 'monthly', 30, '2026-01-01');
    retentionService($grows, 'monthly', 70, '2026-10-20');

    // 20 + 50 + 30 at the start; only the second customer pays less, by 30.
    expect(retentionMonth('2026-10'))->toBe([3, 0, '0.0', '100.00', '30.00', '30.0']);
});

it('counts suspended and reactivated services as running', function () {
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01', null, 'suspended');
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01', '2026-06-10', 'active');

    expect(retentionMonth('2026-06'))->toBe([2, 0, '0.0', '20.00', '0.00', '0.0'])
        ->and(retentionMonth('2026-12'))->toBe([2, 0, '0.0', '20.00', '0.00', '0.0']);
});

it('leaves out what never was a recurring customer', function () {
    $new = fn () => Client::factory()->create();

    retentionService($new(), 'monthly', 10, '2026-01-01');
    retentionService($new(), 'onetime', 500, '2026-01-01', '2026-10-05');
    retentionService($new(), 'free account', 5, '2026-01-01', '2026-10-05');
    retentionService($new(), 'monthly', 0, '2026-01-01', '2026-10-05');
    retentionService($new(), 'monthly', 10, '2026-01-01', null, 'pending');
    retentionService($new(), 'monthly', 10, '2026-01-01', '2026-10-05', 'fraud');

    // An order placed on 20 September and cancelled unpaid on 5 October...
    retentionInvoice(retentionService($new(), 'monthly', 10, '2026-09-20', '2026-10-05', 'cancelled'), 'cancelled');
    expect(retentionMonth('2026-10'))->toBe([1, 0, '0.0', '10.00', '0.00', '0.0']);

    // ...and the same with its first invoice paid: a customer who left.
    $left = retentionService($new(), 'monthly', 10, '2026-09-20', '2026-10-05', 'cancelled');
    retentionInvoice($left, 'paid');
    retentionInvoice($left, 'cancelled');
    expect(retentionMonth('2026-10'))->toBe([2, 1, '50.0', '20.00', '10.00', '50.0']);
});

it('counts ended services without an end date apart, in no month', function () {
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01');
    $notes = fn () => implode("\n", (new CustomerRetentionReport)->generate(Request::create('/'))['notes']);
    expect($notes())->not->toContain('no end date on record');

    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01', null, 'cancelled');
    retentionService(Client::factory()->create(), 'onetime', 10, '2026-01-01', null, 'cancelled');

    expect($notes())->toContain('no end date on record: 1.')
        ->and(retentionMonth('2026-11'))->toBe([1, 0, '0.0', '10.00', '0.00', '0.0']);
});

it('leaves out a deleted account, like the other reports', function () {
    retentionService(Client::factory()->create(), 'monthly', 10, '2026-01-01');
    $client = Client::factory()->create();
    retentionService($client, 'monthly', 10, '2026-01-01');
    // The mark alone: deleting through the model takes the services with it.
    DB::table('clients')->where('id', $client->id)->update(['deleted_at' => '2026-10-05 12:00:00']);

    expect(retentionMonth('2026-10'))->toBe([1, 0, '0.0', '10.00', '0.00', '0.0']);
});

it('no longer reads as full retention when every customer has left', function () {
    $clients = Client::factory()->count(2)->create(['status' => 'active']);
    $clients->each(fn ($c) => retentionService($c, 'monthly', 10, '2026-01-01', '2026-11-10'));

    expect(retentionMonth('2026-11'))->toBe([2, 2, '100.0', '20.00', '20.00', '100.0'])
        ->and($clients->map->fresh()->pluck('status.value')->unique()->all())->toBe(['active']);
});

it('shows the table, the account figures and the notes on the page', function () {
    $clients = Client::factory()->count(101)->create();
    $clients->each(fn ($c) => retentionService($c, 'monthly', 10, '2026-01-01'));
    $admin = Admin::factory()->create();

    $html = $this->actingAs($admin, 'admin')->get(route('admin.reports.show', 'customer-retention'))->assertOk()
        ->assertSee('2026-12 (so far)')->assertSee('Customer Churn %')->assertSee('Accounts Marked Active')
        ->assertSee('Past prices are not stored')->assertSee('1,010.00')->assertDontSee('Retention Rate')
        ->getContent();

    // A count is a whole number, above a hundred too.
    expect($html)->toMatch('#<td[^>]*>\s*101\s*</td>#')->not->toContain('101.00');

    $csv = explode("\n", $this->actingAs($admin, 'admin')->get(route('admin.reports.export', 'customer-retention'))->streamedContent());
    expect($csv[0])->toContain('Customers at Start')
        ->and($csv[2])->toBe('2026-11,101,0,0.0,1010.00,0.00,0.0');
});
