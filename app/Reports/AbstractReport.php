<?php

namespace App\Reports;

use App\Contracts\ReportModuleInterface;
use App\Services\MassPaymentService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

abstract class AbstractReport implements ReportModuleInterface
{
    public function getSlug(): string
    {
        return Str::slug($this->getTitle());
    }

    public function hasDateFilter(): bool
    {
        return true;
    }

    /**
     * A report that reads a year ('year') or a month ('month') instead of a
     * date range says so here, and the report page offers that choice. Not on
     * ReportModuleInterface, so reports written against it keep working.
     */
    public function periodFilter(): ?string
    {
        return null;
    }

    public function hasCurrencyFilter(): bool
    {
        return false;
    }

    public function canExport(): bool
    {
        return true;
    }

    /**
     * Get date range from request with sensible defaults.
     */
    protected function getDateRange(Request $request): array
    {
        // r142-endofday: these are two dates. A column that carries a time -
        // invoices.date_paid is a timestamp - must be filtered to the end of
        // the closing day, or everything taken after midnight on it falls
        // outside the report. Reports that filter a timestamp append
        // ' 23:59:59' to $to; the ones that filter a date column do not need to.
        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to = $request->input('to', now()->toDateString());

        return [$from, $to];
    }

    /**
     * Get year from request.
     */
    protected function getYear(Request $request): int
    {
        return (int) $request->input('year', now()->year);
    }

    /**
     * Get month from request.
     */
    protected function getMonth(Request $request): int
    {
        return (int) $request->input('month', now()->month);
    }

    /**
     * Keep the paid invoices of a query on invoices, each with its credit notes.
     *
     * A full refund takes an invoice off 'paid', while its credit note is a
     * paid invoice with negative amounts: reading 'paid' alone took the refund
     * off twice. An invoice with a credit note stays, in the month it was paid,
     * and the note takes it back in the month of the refund.
     *
     * A note only counts beside its invoice. One that was never paid in full,
     * was cancelled, or brought in money for other invoices is not in the
     * report, so its note has nothing there to take back.
     */
    protected function wherePaidOrCredited(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->where('invoices.status', 'paid')
                ->orWhere(fn (Builder $q) => $q->where('invoices.status', 'refunded')
                    ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('invoices as notes')
                        ->whereColumn('notes.credited_invoice_id', 'invoices.id'))))
            ->where(fn (Builder $q) => $q->whereNull('invoices.credited_invoice_id')
                ->orWhereExists(fn (Builder $q) => $q->selectRaw('1')->from('invoices as credited')
                    ->whereColumn('credited.id', 'invoices.credited_invoice_id')
                    ->whereIn('credited.status', ['paid', 'refunded'])
                    ->whereNotNull('credited.date_paid')
                    ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('invoice_items as credited_items')
                        ->whereColumn('credited_items.invoice_id', 'credited.id')
                        ->whereIn('credited_items.type', ['AddFunds', MassPaymentService::ITEM_TYPE]))));
    }
}
