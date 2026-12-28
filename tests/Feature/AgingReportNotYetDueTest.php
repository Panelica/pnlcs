<?php

use App\Models\Client;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Reports\AgingInvoicesReport;

/**
 * The aging report put every invoice up to 30 days late in "0-30 days", and an
 * invoice due in two weeks is "up to 30 days late" too: a renewal invoiced
 * ahead of its due date stood among the late ones.
 */

/** An unpaid invoice, due this many days ago (a minus is a due date to come). */
function agingInvoice(int $daysLate, float $total = 100): Invoice
{
    // The day the report counts from is the database's.
    $today = Carbon::parse(DB::selectOne('SELECT CURDATE() AS today')->today);

    return Invoice::factory()->create([
        'client_id' => Client::factory(), 'status' => 'unpaid', 'subtotal' => $total, 'total' => $total,
        'date' => $today->copy()->subDays(120)->toDateString(),
        'due_date' => $today->copy()->subDays($daysLate)->toDateString(),
    ]);
}

/** The report's rows for these invoices only, in the report's order. */
function agingRows(Invoice ...$invoices): array
{
    $ids = array_map(fn (Invoice $invoice) => $invoice->id, $invoices);
    $report = (new AgingInvoicesReport)->generate(Request::create('/'));

    return array_values(array_filter($report['rows'], fn ($row) => in_array($row->id, $ids, true)));
}

it('keeps an invoice that is not due yet apart from a late one', function () {
    $rows = agingRows(agingInvoice(-14, 1000), agingInvoice(10, 200));

    $owed = [];
    foreach ($rows as $row) {
        $owed[$row->aging_bracket] = ($owed[$row->aging_bracket] ?? 0) + (float) $row->balance;
    }

    expect($owed)->toEqual(['1-30 days' => 200.0, 'Not yet due' => 1000.0]);
});

it('puts an invoice in the group for its days', function (int $daysLate, string $group) {
    $rows = agingRows(agingInvoice($daysLate));

    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->days_overdue)->toBe($daysLate)
        ->and($rows[0]->aging_bracket)->toBe($group);
})->with([
    'due in 14 days' => [-14, 'Not yet due'],
    'due tomorrow' => [-1, 'Not yet due'],
    'due today' => [0, 'Not yet due'],
    '1 day late' => [1, '1-30 days'],
    '30 days late' => [30, '1-30 days'],
    '31 days late' => [31, '31-60 days'],
    '60 days late' => [60, '31-60 days'],
    '61 days late' => [61, '61-90 days'],
    '90 days late' => [90, '61-90 days'],
    '91 days late' => [91, '90+ days'],
]);

it('still lists the longest overdue first', function () {
    $rows = agingRows(agingInvoice(0), agingInvoice(91), agingInvoice(-14), agingInvoice(31));

    expect(array_map(fn ($row) => (int) $row->days_overdue, $rows))->toBe([91, 31, 0, -14]);
});
