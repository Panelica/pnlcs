<?php

namespace Modules\Reports;

use App\Enums\InvoiceStatus;
use App\Enums\ServiceStatus;
use App\Models\Currency;
use App\Models\Service;
use App\Reports\AbstractReport;
use App\Services\BillingCycleHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CustomerRetentionReport extends AbstractReport
{
    /** Whole months shown before the current one. */
    private const MONTHS = 12;

    /** A suspended service has not ended yet, so its customer is still one. */
    private const LIVE = [ServiceStatus::Active->value, ServiceStatus::Suspended->value];

    /** Pending never started, and fraud was never a customer: in neither list. */
    private const ENDED = [ServiceStatus::Terminated->value, ServiceStatus::Cancelled->value, ServiceStatus::Completed->value];

    public function getTitle(): string
    {
        return 'Customer Retention';
    }

    public function getDescription(): string
    {
        return 'Average customer lifetime and churn';
    }

    public function getCategory(): string
    {
        return 'Client';
    }

    /**
     * Churn by month, newest first.
     *
     * The report used to divide the active accounts by all accounts. Nothing
     * sets an account inactive when its services end, so a shop every customer
     * had left could still read 100%. That figure stays, under the table and
     * named for what it is; churn is read from when services started and ended.
     *
     * @return array<string, array<int, mixed>>
     */
    public function generate(Request $request): array
    {
        [$dated, $undated] = $this->recurringServices()->partition(fn ($s) => $s->live || $s->end !== null);

        $rows = [];
        if ($dated->isNotEmpty()) {
            $thisMonth = Carbon::today()->startOfMonth();
            for ($i = 0; $i <= self::MONTHS; $i++) {
                $rows[] = $this->month($dated, $thisMonth->copy()->subMonthsNoOverflow($i));
            }
        }

        $notes = [
            __('reports.churn_note_customers'),
            __('reports.churn_note_lost'),
            __('reports.churn_note_revenue', ['currency' => Currency::getDefault()->code ?? '']),
            __('reports.churn_note_limits'),
            __('reports.churn_note_accounts'),
        ];
        if ($undated->isNotEmpty()) {
            array_unshift($notes, __('reports.churn_note_undated', ['count' => $undated->count()]));
        }

        return [
            'columns' => ['Month', 'Customers at Start', 'Customers Lost', 'Customer Churn %', 'MRR at Start', 'Revenue Lost', 'Revenue Churn %'],
            'rows' => $rows,
            'summary' => $this->accounts(),
            'notes' => $notes,
        ];
    }

    /**
     * One month: who had a recurring service when it began, and what those
     * same customers have when it ends (for the current month, up to and
     * including today). Customers gained in between are not looked at.
     *
     * @param  Collection<int, object>  $services
     */
    private function month(Collection $services, Carbon $start): object
    {
        $next = $start->copy()->addMonthNoOverflow();
        $current = $start->isSameMonth(Carbon::today());

        $before = $this->revenueByCustomer($services, $start->toDateString());
        $after = $this->revenueByCustomer($services, ($current ? Carbon::tomorrow() : $next)->toDateString());

        $customers = count($before);
        $lost = count(array_diff_key($before, $after));
        $mrr = array_sum($before);
        // Per customer and never below zero: a service replaced by another is
        // no loss, and one customer's new service does not hide what another
        // stopped paying.
        $revenueLost = 0.0;
        foreach ($before as $client => $amount) {
            $revenueLost += max(0.0, $amount - ($after[$client] ?? 0.0));
        }

        $month = $start->format('Y-m');

        return (object) [
            'month' => $current ? __('reports.month_so_far', ['month' => $month]) : $month,
            'customers' => $customers,
            'lost' => $lost,
            // Nobody to lose is not the same as nobody lost: blank, not 0.
            'customer_churn' => $customers > 0 ? number_format($lost / $customers * 100, 1, '.', '') : '',
            'mrr' => number_format($mrr, 2, '.', ''),
            'revenue_lost' => number_format($revenueLost, 2, '.', ''),
            'revenue_churn' => $customers > 0 ? number_format($revenueLost / $mrr * 100, 1, '.', '') : '',
        ];
    }

    /**
     * Monthly revenue per customer as a day begins: services that started
     * before it and had not ended by then.
     *
     * @param  Collection<int, object>  $services
     * @return array<int, float>
     */
    private function revenueByCustomer(Collection $services, string $day): array
    {
        $revenue = [];
        foreach ($services as $service) {
            if ($service->start < $day && ($service->end === null || $service->end >= $day)) {
                $revenue[$service->client_id] = ($revenue[$service->client_id] ?? 0.0) + $service->monthly;
            }
        }

        return $revenue;
    }

    /**
     * Every service that was ever charged for by the month, with the day it
     * started and the day it ended (null while it runs).
     *
     * Deleting an account deletes its services as well, so a deleted customer
     * is in no month, not even the ones they were a customer in.
     *
     * @return Collection<int, object>
     */
    private function recurringServices(): Collection
    {
        // Whether any invoice for a service was ever paid. A cancelled order
        // has a start and an end date as well, but with only unpaid invoices
        // it never was a customer. No invoice at all says nothing (services
        // added by staff or imported), so those stay in.
        $paid = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('services', fn ($join) => $join->on('services.id', '=', 'invoice_items.rel_id')->on('services.client_id', '=', 'invoices.client_id'))
            ->whereIn('invoice_items.type', ['Hosting', 'Service', 'hosting', 'service'])
            ->whereIn('services.status', self::ENDED)
            ->groupBy('services.id')
            ->selectRaw('services.id, MAX(CASE WHEN invoices.status IN (?, ?, ?) THEN 1 ELSE 0 END) as paid', [
                InvoiceStatus::Paid->value, InvoiceStatus::PartiallyPaid->value, InvoiceStatus::Refunded->value,
            ])
            ->pluck('paid', 'services.id');

        return DB::table('services')
            ->join('clients', 'clients.id', '=', 'services.client_id')
            ->whereNull('clients.deleted_at')
            ->whereIn('services.status', [...self::LIVE, ...self::ENDED])
            ->where('services.amount', '>', 0)
            ->select('services.id', 'services.client_id', 'services.status', 'services.billing_cycle', 'services.amount', 'services.registration_date', 'services.created_at', 'services.termination_date')
            ->get()
            // One-time and free cycles have no length.
            ->filter(fn ($s) => BillingCycleHelper::months($s->billing_cycle ?: 'Monthly') !== null && (int) ($paid[$s->id] ?? 1) === 1)
            ->map(function ($s) {
                $live = in_array(strtolower($s->status), self::LIVE, true);

                return (object) [
                    'client_id' => $s->client_id,
                    'live' => $live,
                    'start' => substr((string) ($s->registration_date ?? $s->created_at), 0, 10),
                    // A service put back to work keeps its old end date, so
                    // the status decides whether that date counts.
                    'end' => $live || ! $s->termination_date ? null : substr((string) $s->termination_date, 0, 10),
                    'monthly' => (float) $s->amount / Service::monthsInCycle($s->billing_cycle),
                ];
            })->values();
    }

    /**
     * The accounts as they stand today.
     *
     * @return list<object>
     */
    private function accounts(): array
    {
        $active = DB::table('clients')->whereNull('deleted_at')->where('status', 'active')->count();
        $inactive = DB::table('clients')->whereNull('deleted_at')->where('status', '!=', 'active')->count();
        $total = $active + $inactive;
        $avgAge = DB::table('clients')->whereNull('deleted_at')->where('status', 'active')->selectRaw('AVG(DATEDIFF(NOW(), created_at)) as avg_days')->value('avg_days');

        return [
            (object) ['metric' => 'Active Clients', 'value' => $active],
            (object) ['metric' => 'Inactive/Closed', 'value' => $inactive],
            (object) ['metric' => 'Accounts Marked Active', 'value' => $total > 0 ? round(($active / $total) * 100, 1).'%' : 'N/A'],
            (object) ['metric' => 'Avg Client Age (days)', 'value' => round($avgAge ?? 0)],
        ];
    }

    public function hasDateFilter(): bool
    {
        return false;
    }
}
