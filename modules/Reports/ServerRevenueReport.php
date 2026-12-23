<?php

namespace Modules\Reports;

use App\Models\Service;
use App\Reports\AbstractReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServerRevenueReport extends AbstractReport
{
    public function getTitle(): string
    {
        return 'Server Revenue Forecast';
    }

    public function getDescription(): string
    {
        return 'Revenue per server from active services';
    }

    public function getCategory(): string
    {
        return 'Service';
    }

    public function generate(Request $request): array
    {
        // A yearly price is not a monthly one. Summing services.amount and
        // calling the total "Monthly Revenue" overstated the forecast by the
        // length of each billing cycle - twelvefold for an annual service.
        // How long a cycle is comes from Service::monthsInCycle(), which knows a
        // term of months ("10months") as well as the six names. The database
        // adds up each cycle, so only a handful of rows is divided here.
        $rows = DB::table('services')
            ->leftJoin('servers', 'servers.id', '=', 'services.server_id')
            ->selectRaw('servers.name as server, services.billing_cycle, COUNT(services.id) as services_count, SUM(services.amount) as amount')
            ->where('services.status', 'active')
            ->groupBy('servers.name', 'services.billing_cycle')->get()
            ->groupBy('server')
            ->map(fn ($cycles) => (object) [
                'server' => $cycles->first()->server ?? 'Unassigned',
                'services_count' => (int) $cycles->sum('services_count'),
                'monthly_revenue' => number_format($cycles->sum(fn ($c) => (float) $c->amount / Service::monthsInCycle($c->billing_cycle)), 2, '.', ''),
            ])
            ->sortByDesc(fn ($row) => (float) $row->monthly_revenue)->values();

        return ['columns' => ['Server', 'Services', 'Monthly Revenue'], 'rows' => $rows->toArray(), 'totals' => ['Total', $rows->sum('services_count'), round($rows->sum('monthly_revenue'), 2)]];
    }

    public function hasDateFilter(): bool
    {
        return false;
    }
}
