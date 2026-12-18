<?php

use App\Models\CancellationRequest;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Reports\IncomeForecastReport;

/**
 * The income forecast left out every service due today: next_due_date is a
 * DATE and was compared with now(), a date and time, so today read as already
 * past. It also counted each service once, at its next due date, so a monthly
 * service showed one renewal in a year it renews twelve times.
 *
 * The test database may already hold services, so each test reads the report
 * before and after its own services and checks only the difference.
 */
function incomeForecast(): array
{
    $report = (new IncomeForecastReport)->generate(Request::create('/'));
    $months = [];
    foreach ($report['rows'] as $row) {
        $months[$row->month] = ['renewals' => (int) $row->renewals, 'cents' => (int) round((float) $row->projected * 100)];
    }

    return $months;
}

/** What the services a test made added to the report, by month. */
function incomeForecastAdded(array $before, array $after): array
{
    $added = [];
    foreach ($after as $month => $sum) {
        $renewals = $sum['renewals'] - ($before[$month]['renewals'] ?? 0);
        $cents = $sum['cents'] - ($before[$month]['cents'] ?? 0);
        if ($renewals !== 0 || $cents !== 0) {
            $added[$month] = [$renewals, (float) ($cents / 100)];
        }
    }

    return $added;
}

beforeEach(function () {
    // Mid-morning, so a DATE compared with now() would read as already past.
    $this->travelTo(Carbon::parse('2026-12-18 10:30:00'));
});

it('counts a service due today', function () {
    $before = incomeForecast();
    Service::factory()->create(['billing_cycle' => 'Annually', 'amount' => 120, 'next_due_date' => '2026-12-18', 'auto_renew' => true]);

    expect(incomeForecastAdded($before, incomeForecast()))->toBe(['2026-12' => [1, 120.0]]);
});

it('projects each renewal a service will be invoiced for in the next twelve months', function () {
    $before = incomeForecast();
    $totalsBefore = (new IncomeForecastReport)->generate(Request::create('/'))['totals'];
    // Monthly from 20 December: twelve renewals, December to November.
    Service::factory()->create(['billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => '2026-12-20', 'auto_renew' => true]);
    // Annually in March: one.
    Service::factory()->create(['billing_cycle' => 'Annually', 'amount' => 120, 'next_due_date' => '2027-03-01', 'auto_renew' => true]);
    // Quarterly from 31 January, clamped the way a paid renewal moves it:
    // 31 Jan, 30 Apr, 30 Jul, 30 Oct.
    Service::factory()->create(['billing_cycle' => 'Quarterly', 'amount' => 30, 'next_due_date' => '2027-01-31', 'auto_renew' => true]);
    // Monthly from today: twelve, the last on 18 November.
    Service::factory()->create(['billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => '2026-12-18', 'auto_renew' => true]);

    $added = incomeForecastAdded($before, incomeForecast());
    $totals = (new IncomeForecastReport)->generate(Request::create('/'))['totals'];

    expect($added)->toBe([
        '2026-12' => [2, 20.0],
        '2027-01' => [3, 50.0],
        '2027-02' => [2, 20.0],
        '2027-03' => [3, 140.0],
        '2027-04' => [3, 50.0],
        '2027-05' => [2, 20.0],
        '2027-06' => [2, 20.0],
        '2027-07' => [3, 50.0],
        '2027-08' => [2, 20.0],
        '2027-09' => [2, 20.0],
        '2027-10' => [3, 50.0],
        '2027-11' => [2, 20.0],
    ])
        ->and(array_sum(array_column($added, 0)))->toBe(29)
        ->and(array_sum(array_column($added, 1)))->toBe(480.0)
        ->and($totals[1] - $totalsBefore[1])->toBe(29)
        ->and(round($totals[2] - $totalsBefore[2], 2))->toBe(480.0);
});

it('shows a service the renewal run will not invoice once, at its due date', function () {
    $before = incomeForecast();
    Service::factory()->create(['billing_cycle' => 'onetime', 'amount' => 50, 'next_due_date' => '2027-02-10', 'auto_renew' => true]);
    Service::factory()->create(['billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => '2027-02-10', 'auto_renew' => false]);
    Service::factory()->create(['billing_cycle' => 'Monthly', 'amount' => 0, 'next_due_date' => '2027-02-10', 'auto_renew' => true]);
    $cancelling = Service::factory()->create(['billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => '2027-02-10', 'auto_renew' => true]);
    CancellationRequest::create(['service_id' => $cancelling->id, 'type' => 'end_of_billing', 'reason' => 'Moving on']);

    expect(incomeForecastAdded($before, incomeForecast()))->toBe(['2027-02' => [4, 70.0]]);
});

it('covers twelve months from today and not the same day a year on', function () {
    $before = incomeForecast();
    Service::factory()->create(['billing_cycle' => 'Annually', 'amount' => 100, 'next_due_date' => '2027-12-17', 'auto_renew' => true]);
    Service::factory()->create(['billing_cycle' => 'Annually', 'amount' => 200, 'next_due_date' => '2027-12-18', 'auto_renew' => true]);
    Service::factory()->create(['billing_cycle' => 'Annually', 'amount' => 400, 'next_due_date' => '2026-12-17', 'auto_renew' => true]);

    expect(incomeForecastAdded($before, incomeForecast()))->toBe(['2027-12' => [1, 100.0]]);
});
