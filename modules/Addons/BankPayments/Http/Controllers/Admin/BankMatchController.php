<?php

namespace Modules\Addons\BankPayments\Http\Controllers\Admin;

use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Addons\BankPayments\Models\BankMatch;
use Modules\Addons\BankPayments\Models\BankTransaction;
use Modules\Addons\BankPayments\Services\BankPaymentImporter;
use Modules\Addons\BankPayments\Services\BankPaymentsSettings;
use Modules\Addons\BankPayments\Services\InvoiceMatcher;

class BankMatchController extends BankPaymentsController
{
    public function index(Request $request): View
    {
        $this->ensureActive();

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,review,ambiguous,auto_ready,unmatched,manual_currency,error,rejected'],
            'verification' => ['nullable', 'string', 'in:confirmed,unconfirmed'],
        ]);

        $queueStatuses = [
            'pending', 'review', 'ambiguous', 'auto_ready',
            'unmatched', 'manual_currency', 'error',
        ];
        $filterStatuses = [...$queueStatuses, 'rejected'];

        // One status arrives as a string, and whereIn() wants a list: handed
        // the string it answered with a 500 (#511).
        $selectedStatus = $validated['status'] ?? null;
        $selectedVerification = $validated['verification'] ?? null;

        $transactions = BankTransaction::query()
            ->with(['message.mailbox', 'matches.invoice.client'])
            ->whereIn('matching_status', $selectedStatus ? [$selectedStatus] : $queueStatuses)
            ->when($selectedVerification === 'confirmed', fn ($query) => $query->whereNotNull('verified_at'))
            ->when($selectedVerification === 'unconfirmed', fn ($query) => $query->whereNull('verified_at'))
            ->latest('transaction_date')
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        return view('bank-payments::admin.matches.index', [
            'transactions' => $transactions,
            'statuses' => $filterStatuses,
            'selectedStatus' => $selectedStatus,
            'selectedVerification' => $selectedVerification,
            'mode' => BankPaymentsSettings::mode(),
        ]);
    }

    public function approve(Request $request, BankMatch $match, BankPaymentImporter $importer): RedirectResponse
    {
        $this->ensureActive();

        $validated = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        /** @var Admin|null $admin */
        $admin = auth('admin')->user();
        $result = $importer->import($match, $admin, isset($validated['amount']) ? (float) $validated['amount'] : null, 'manual');

        return back()->with(
            $result['success'] ? 'success' : 'error',
            $result['message']
        );
    }

    public function rematch(BankTransaction $transaction, InvoiceMatcher $matcher): RedirectResponse
    {
        $this->ensureActive();

        abort_if(in_array((string) $transaction->matching_status, ['imported', 'rejected'], true), 404);
        abort_if($transaction->import()->where('status', 'imported')->exists(), 404);

        $result = $matcher->match($transaction);

        return back()->with(
            $result['status'] === 'unmatched' ? 'info' : 'success',
            __('bank-payments::matches.rematched', ['status' => __('bank-payments::matches.status_'.$result['status'])])
        );
    }

    public function restore(BankTransaction $transaction, InvoiceMatcher $matcher): RedirectResponse
    {
        $this->ensureActive();

        abort_unless((string) $transaction->matching_status === 'rejected', 404);
        abort_if($transaction->import()->where('status', 'imported')->exists(), 404);

        $transaction->update([
            'matching_status' => 'pending',
            'matching_score' => null,
            'matching_reason' => null,
            'matched_at' => null,
        ]);

        $result = $matcher->match($transaction);

        return back()->with('success', __('bank-payments::matches.restored', [
            'status' => __('bank-payments::matches.status_'.$result['status']),
        ]));
    }

    public function dismiss(BankTransaction $transaction): RedirectResponse
    {
        $this->ensureActive();

        abort_if(in_array((string) $transaction->matching_status, ['imported', 'rejected'], true), 404);
        abort_if($transaction->import()->where('status', 'imported')->exists(), 404);

        $reason = __('bank-payments::matches.not_service_reason');

        $transaction->update([
            'matching_status' => 'rejected',
            'matching_reason' => $reason,
            'matched_at' => now(),
        ]);

        $transaction->matches()->update([
            'status' => 'rejected',
            'reason' => $reason,
            'reviewed_by' => auth('admin')->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('success', __('bank-payments::matches.dismissed'));
    }

    public function reject(BankMatch $match): RedirectResponse
    {
        $this->ensureActive();

        $match->update([
            'status' => 'rejected',
            'reviewed_by' => auth('admin')->id(),
            'reviewed_at' => now(),
        ]);

        // Rejecting a candidate says this invoice is not the one; the money
        // still arrived. The transfer stays in the queue with the candidates
        // left, or with none for staff to assign by hand. Removing the
        // transfer itself is the separate dismiss action.
        $transaction = $match->transaction;

        if ($transaction) {
            $remaining = $transaction->matches()->where('status', 'proposed')->count();

            $transaction->update([
                'matching_status' => match (true) {
                    $remaining > 1 => 'ambiguous',
                    $remaining === 1 => 'review',
                    default => 'unmatched',
                },
                'matching_reason' => __('bank-payments::imports.rejected'),
                'matched_at' => now(),
            ]);
        }

        return back()->with('success', __('bank-payments::imports.rejected'));
    }
}
