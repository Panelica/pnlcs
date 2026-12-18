<?php

namespace Modules\Reports;

use App\Reports\AbstractReport;
use App\Services\BillingCycleHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IncomeForecastReport extends AbstractReport
{
    public function getTitle(): string { return 'Income Forecast'; }

    public function getDescription(): string { return 'Projected income from upcoming renewals'; }

    public function getCategory(): string { return 'Financial'; }

    /**
     * The renewals of the next twelve months, from today up to the same day
     * a year on, by month.
     *
     * next_due_date is a DATE. Compared with now(), a date and time, a
     * service due today read as earlier than the bound and was left out, so
     * the bounds are dates.
     *
     * Each service also counted once, at its next due date, so a monthly
     * service showed one renewal in a year it renews twelve times. A service
     * the nightly run will invoice is stepped through the window with
     * BillingCycleHelper::advance(), the step a paid renewal moves its due
     * date by, so the months here are the months the invoices fall due. One
     * the run will not invoice - renewal turned off, a cancellation waiting,
     * nothing to charge, or no recurring cycle such as onetime - shows once
     * at its due date, as before.
     */
    public function generate(Request $request): array
    {
        $from = Carbon::today();
        $until = $from->copy()->addMonthsNoOverflow(12);

        $services = DB::table('services')
            ->join('products', 'products.id', '=', 'services.product_id')
            ->where('services.status', 'active')
            ->where('services.next_due_date', '>=', $from->toDateString())
            ->where('services.next_due_date', '<', $until->toDateString())
            ->select('services.next_due_date', 'services.billing_cycle', 'services.amount', 'services.auto_renew')
            ->selectRaw('exists (select 1 from cancellation_requests where cancellation_requests.service_id = services.id and cancellation_requests.processed_at is null) as cancelling')
            ->get();

        $months = [];
        foreach ($services as $service) {
            $cycle = $service->billing_cycle ?: 'Monthly';
            $renews = (bool) $service->auto_renew
                && ! $service->cancelling
                && (float) $service->amount > 0
                && BillingCycleHelper::months($cycle) !== null;
            $cents = (int) round((float) $service->amount * 100);

            $due = Carbon::parse($service->next_due_date)->startOfDay();
            while ($due->lt($until)) {
                $month = $due->format('Y-m');
                $months[$month] ??= ['renewals' => 0, 'cents' => 0];
                $months[$month]['renewals']++;
                $months[$month]['cents'] += $cents;

                if (! $renews) {
                    break;
                }
                $due = BillingCycleHelper::advance($due, $cycle);
            }
        }
        ksort($months);

        $rows = [];
        foreach ($months as $month => $sum) {
            $rows[] = (object) ['month' => $month, 'renewals' => $sum['renewals'], 'projected' => self::money($sum['cents'])];
        }

        return [
            'columns' => ['Month', 'Renewals Due', 'Projected Income'],
            'rows' => $rows,
            'totals' => ['Total', array_sum(array_column($months, 'renewals')), array_sum(array_column($months, 'cents')) / 100.0],
        ];
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public function hasDateFilter(): bool { return false; }
}
