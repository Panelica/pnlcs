<?php

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Http\Request;
use Modules\Reports\ServerRevenueReport;

/**
 * Revenue per server.
 *
 * The report summed services.amount and printed it under "Monthly Revenue"
 * without looking at how often that amount is actually charged. On the live
 * install every active service is billed annually, so the forecast was twelve
 * times what the servers really bring in each month.
 */
function forecastService(string $cycle, float $amount, Server $server): Service
{
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id]);

    return Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => $product->id,
        'server_id' => $server->id,
        'status' => 'active',
        'billing_cycle' => $cycle,
        'amount' => $amount,
    ]);
}

function forecastRows(): array
{
    return (new ServerRevenueReport)->generate(Request::create('/'))['rows'];
}

it('spreads a yearly price across the year', function () {
    $server = Server::factory()->create(['name' => 'Forecast One', 'type' => 'cpanel']);
    forecastService('Annually', 120.00, $server);

    $row = collect(forecastRows())->firstWhere('server', 'Forecast One');

    expect(round((float) $row->monthly_revenue, 2))->toBe(10.00);
});

it('handles every billing cycle the cart can sell', function () {
    $server = Server::factory()->create(['name' => 'Forecast Two', 'type' => 'cpanel']);

    forecastService('Monthly', 10.00, $server);        // 10
    forecastService('Quarterly', 30.00, $server);      // 10
    forecastService('Semi-Annually', 60.00, $server);  // 10
    forecastService('Annually', 120.00, $server);      // 10
    forecastService('Biennially', 240.00, $server);    // 10
    forecastService('Triennially', 360.00, $server);   // 10

    $row = collect(forecastRows())->firstWhere('server', 'Forecast Two');

    expect(round((float) $row->monthly_revenue, 2))->toBe(60.00)
        ->and((int) $row->services_count)->toBe(6);
});

it('spreads a term of months over its length', function () {
    $server = Server::factory()->create(['name' => 'Forecast Terms', 'type' => 'cpanel']);

    forecastService('monthly', 10.00, $server);     // 10
    forecastService('annually', 120.00, $server);   // 10
    forecastService('10months', 100.00, $server);   // 10
    forecastService('7months', 70.00, $server);     // 10

    $row = collect(forecastRows())->firstWhere('server', 'Forecast Terms');

    expect($row->monthly_revenue)->toBe('40.00')
        ->and((int) $row->services_count)->toBe(4);
});

it('rounds the total of a server, not each cycle on it', function () {
    $server = Server::factory()->create(['name' => 'Forecast Rounding', 'type' => 'cpanel']);

    // 3.3333 + 1.4286 + 0.8333 = 5.5952. Rounded one by one they make 5.59.
    forecastService('quarterly', 10.00, $server);
    forecastService('7months', 10.00, $server);
    forecastService('annually', 10.00, $server);

    $row = collect(forecastRows())->firstWhere('server', 'Forecast Rounding');

    expect($row->monthly_revenue)->toBe('5.60');
});

it('lists the servers by revenue, with services on no server under Unassigned', function () {
    $small = Server::factory()->create(['name' => 'Forecast Small', 'type' => 'cpanel']);
    $large = Server::factory()->create(['name' => 'Forecast Large', 'type' => 'cpanel']);
    $before = (float) (collect(forecastRows())->firstWhere('server', 'Unassigned')->monthly_revenue ?? 0);

    forecastService('10months', 90.00, $small);     // 9: the higher price, the lower revenue
    forecastService('monthly', 80.00, $large);      // 80
    forecastService('5months', 50.00, $small)->update(['server_id' => null]);

    $rows = collect(forecastRows());
    $names = $rows->pluck('server')->values();

    expect($names->search('Forecast Large'))->toBeLessThan($names->search('Forecast Small'))
        ->and(round((float) $rows->firstWhere('server', 'Unassigned')->monthly_revenue - $before, 2))->toBe(10.00);
});

it('keeps counting a cycle it does not know as monthly', function () {
    $server = Server::factory()->create(['name' => 'Forecast Unknown', 'type' => 'cpanel']);

    forecastService('13months', 26.00, $server);
    forecastService('weekly', 5.00, $server);

    $row = collect(forecastRows())->firstWhere('server', 'Forecast Unknown');

    expect($row->monthly_revenue)->toBe('31.00');
});
