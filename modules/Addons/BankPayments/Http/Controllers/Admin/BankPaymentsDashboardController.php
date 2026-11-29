<?php

namespace Modules\Addons\BankPayments\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use App\Models\AddonSetting;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Models\BankMessage;
use Modules\Addons\BankPayments\Models\BankSyncLog;
use Modules\Addons\BankPayments\Models\BankTransaction;
use Modules\Addons\BankPayments\Services\BankCsvImporter;
use Modules\Addons\BankPayments\Services\BankPaymentsSettings;

class BankPaymentsDashboardController extends BankPaymentsController
{
    public function index(): View
    {
        $this->ensureActive();

        return view('bank-payments::admin.dashboard', [
            'mode' => BankPaymentsSettings::mode(),
            'mailboxCount' => BankMailbox::count(),
            'activeMailboxCount' => BankMailbox::where('active', true)->count(),
            'messageCount' => BankMessage::count(),
            'transactionCount' => BankTransaction::count(),
            'pendingMatchCount' => BankTransaction::whereIn('matching_status', ['pending', 'unmatched', 'review', 'ambiguous', 'auto_ready', 'manual_currency', 'error'])->count(),
            'lastSync' => BankSyncLog::with('mailbox')->latest('started_at')->first(),
            'recentMessages' => BankMessage::with('mailbox')->latest('id')->limit(8)->get(),
            'banks' => $banks = BankPaymentsSettings::banks(),
            'defaultBank' => $this->defaultBank($banks),
        ]);
    }

    public function importCsv(Request $request, BankCsvImporter $importer): RedirectResponse
    {
        $this->ensureActive();

        $validated = $request->validate([
            'csv' => ['required', 'file', 'extensions:csv,txt,mt940,sta,940,xml', 'max:10240'],
            'bank' => ['required', Rule::in(array_keys(BankPaymentsSettings::banks()))],
            'parser' => ['nullable', 'string', 'in:standard,bank'],
            'verify_only' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $importer->import(
                $request->file('csv'),
                $validated['bank'],
                $request->boolean('verify_only'),
                $validated['parser'] ?? 'standard'
            );
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        AddonSetting::setSetting('bank_payments', 'csv_default_bank', $validated['bank']);

        if ($result['imported'] === 0 && $result['verified'] === 0 && $result['duplicates'] === 0 && $result['skipped'] === 0) {
            return back()->with('info', __('bank-payments::dashboard.import_no_rows'));
        }

        return back()->with(
            ($result['imported'] > 0 || $result['verified'] > 0) ? 'success' : 'info',
            __('bank-payments::dashboard.import_result', $result)
        );
    }

    private function defaultBank(array $banks): string
    {
        $stored = (string) AddonSetting::getSetting('bank_payments', 'csv_default_bank', '');
        $fallback = (string) (array_key_first($banks) ?? '');

        return $stored !== '' && array_key_exists($stored, $banks) ? $stored : $fallback;
    }

    public function logs(): View
    {
        $this->ensureActive();

        return view('bank-payments::admin.logs.index', [
            'logs' => BankSyncLog::with('mailbox')->latest('started_at')->paginate(30)->withQueryString(),
        ]);
    }
}
