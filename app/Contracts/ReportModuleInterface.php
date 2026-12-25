<?php

namespace App\Contracts;

use Illuminate\Http\Request;

interface ReportModuleInterface
{
    public function getTitle(): string;
    public function getDescription(): string;
    public function getCategory(): string;
    public function getSlug(): string;

    /**
     * Generate report data.
     *
     * 'summary' is a second, small table of metric and value rows under the
     * main one, 'notes' are translated sentences that say how to read it.
     *
     * @return array{columns: array, rows: array, totals?: array, chart?: array, summary?: array, notes?: list<string>}
     */
    public function generate(Request $request): array;

    /**
     * Whether this report supports date range filtering.
     */
    public function hasDateFilter(): bool;

    /**
     * Whether this report supports currency selection.
     */
    public function hasCurrencyFilter(): bool;

    /**
     * Whether this report supports CSV export.
     */
    public function canExport(): bool;
}
