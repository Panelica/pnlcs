<?php

namespace Modules\Ksef\Http\Admin;

use App\Http\Controllers\Controller;
use App\Models\KsefImportedInvoice;
use App\Models\KsefImportRun;
use App\Models\KsefInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Modules\Ksef\Jobs\SubmitInvoiceJob;
use Modules\Ksef\KsefImportLauncher;
use Modules\Ksef\KsefClient;
use Modules\Ksef\KsefService;
use Modules\Ksef\KsefSettings;
use Modules\Ksef\Support\ImportedInvoiceXml;

class KsefController extends Controller
{
    public function __construct(
        protected KsefService $service,
        protected KsefClient $client,
    ) {}

    /**
     * The submission status list, shown under Billing → KSeF status.
     */
    public function index(Request $request)
    {
        $tab = in_array($request->input('tab'), ['sent', 'sales', 'costs'], true)
            ? (string) $request->input('tab')
            : 'sent';

        $year = (int) $request->input('year', now()->year);
        $imported = in_array($tab, ['sales', 'costs'], true);
        $month = (int) $request->input('month', $imported ? 0 : now()->month);

        if ($year < 2000 || $year > (int) now()->year + 1) {
            $year = (int) now()->year;
        }
        if ($imported) {
            if ($month < 0 || $month > 12) {
                $month = 0;
            }
        } elseif ($month < 1 || $month > 12) {
            $month = (int) now()->month;
        }

        $groups = collect();
        $environment = (string) KsefSettings::resolve()['environment'];

        if ($tab === 'sent') {
            // A submission still pending, or one that failed on its first try,
            // has no sent_at yet. It is listed in the month it was queued, so
            // it stays visible and its Resend button reachable.
            $records = KsefInvoice::with(['invoice.client', 'correction'])
                ->where(function ($query) use ($year, $month): void {
                    $query->where(function ($sent) use ($year, $month): void {
                        $sent->whereYear('sent_at', $year)->whereMonth('sent_at', $month);
                    })->orWhere(function ($queued) use ($year, $month): void {
                        $queued->whereNull('sent_at')
                            ->whereYear('created_at', $year)
                            ->whereMonth('created_at', $month);
                    });
                })
                ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                ->orderByDesc('id')
                ->paginate(20);
        } else {
            $query = KsefImportedInvoice::query()
                ->where('environment', $environment)
                ->where('direction', $tab === 'sales' ? 'sales' : 'cost')
                ->whereYear('issue_date', $year)
                ->orderByDesc('issue_date')
                ->orderByDesc('id');

            if ($month > 0) {
                $query->whereMonth('issue_date', $month);
            }

            $records = $query->get();

            // Imported invoices are shown grouped by year and month, with
            // monthly totals, instead of a flat paginated list.
            $groups = $records
                ->groupBy(function (KsefImportedInvoice $invoice): string {
                    return $invoice->issue_date?->format('Y-m') ?? '0000-00';
                })
                ->sortKeysDesc()
                ->map(function ($rows, string $key): array {
                    return [
                        'key' => $key,
                        'year' => substr($key, 0, 4),
                        'month' => (int) substr($key, 5, 2),
                        'records' => $rows,
                        'count' => $rows->count(),
                        'net' => (float) $rows->sum(fn ($r) => (float) $r->net),
                        'vat' => (float) $rows->sum(fn ($r) => (float) $r->vat),
                        'gross' => (float) $rows->sum(fn ($r) => (float) $r->gross),
                    ];
                })
                ->values();
        }

        $importRun = KsefImportRun::where('environment', $environment)->latest('id')->first();

        return view('admin.ksef.index', [
            'records' => $records,
            'groups' => $groups,
            'tab' => $tab,
            'year' => $year,
            'month' => $month,
            'years' => range((int) now()->year + 1, 2020),
            'months' => range(1, 12),
            'environment' => $environment,
            'environmentLabels' => KsefSettings::environmentLabels(),
            'importRun' => $importRun,
        ]);
    }

    public function showImported(KsefImportedInvoice $imported): View
    {
        $document = ImportedInvoiceXml::parse($imported->xml);
        $displayAmounts = [];
        foreach (['net', 'vat', 'gross'] as $key) {
            $value = $imported->{$key};
            $documentAmount = (float) ($document['totals'][$key] ?? 0);
            $displayAmounts[$key] = ($value === null || ((float) $value == 0.0 && $documentAmount > 0))
                ? ($documentAmount > 0 ? $documentAmount : $value)
                : (float) $value;
        }

        return view('admin.ksef.imported-show', [
            'imported' => $imported,
            'document' => $document,
            'displayAmounts' => $displayAmounts,
        ]);
    }

    public function downloadImportedXml(KsefImportedInvoice $imported): Response
    {
        abort_unless(filled($imported->xml), 404);

        return response($imported->xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.$imported->ksef_number.'.xml"',
        ]);
    }

    public function import(KsefImportLauncher $launcher)
    {
        $result = $launcher->start();

        return back()->with($result['started'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Test the connection to the KSeF API.
     */
    public function test()
    {
        $result = $this->client->testConnection();
        $this->service->logAction('test', [], $result);

        return back()->with(
            $result['success'] ? 'success' : 'error',
            'KSeF: '.$result['message'],
        );
    }

    /**
     * Re-submit a failed or pending invoice to KSeF.
     */
    public function resend(KsefInvoice $record)
    {
        if (! $this->service->canSendManually($record)) {
            return back()->with('error', __('messages.ksef.send_mode_business_only'));
        }

        $record->update(['status' => 'pending', 'error_message' => null]);
        SubmitInvoiceJob::dispatch($record->id, true);

        return back()->with('success', __('messages.ksef.queued'));
    }

    /**
     * Remove a waiting/failed record from the KSeF status list. The invoice
     * itself stays in PNLCS; sent and accepted documents cannot be removed.
     */
    public function destroy(KsefInvoice $record)
    {
        if (! in_array($record->status, ['pending', 'error', 'rejected'], true)) {
            return back()->with('error', __('messages.ksef.delete_not_allowed'));
        }

        $this->service->logAction('deleted', [
            'invoice_id' => $record->invoice_id,
            'ksef_invoice_id' => $record->id,
        ], ['status' => $record->status]);

        $record->delete();

        return back()->with('success', __('messages.ksef.deleted'));
    }

    /**
     * Mark an already-sent invoice as replaced by a correction (korekta).
     *
     * The correction itself is issued as a new invoice from the billing
     * screens; this records that link so the KSeF list shows the original as
     * corrected.
     */
    public function markCorrected(KsefInvoice $record)
    {
        $record->update(['status' => 'corrected']);

        return back()->with('success', __('messages.ksef.marked_corrected'));
    }
}
