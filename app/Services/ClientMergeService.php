<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\PaymentMethod;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bring a customer's second account into the one they keep (#563).
 *
 * A client is the anchor of everything billed, and a merge rewrites every
 * table that points at one; it cannot be undone by hand afterwards. So it is
 * off until the operator turns it on (ClientMergeEnabled), the screen shows
 * what moves with a count per type before anything does, staff type the id
 * of the account being emptied to confirm, it runs in one transaction, and
 * both accounts' activity logs say so.
 *
 * Stored payment methods do not move: a gateway token belongs to the
 * customer record it was made for. References to them from the moved
 * services and invoices are cleared, so nothing charges the old account's
 * card for the kept account; the customer adds the card again.
 *
 * The emptied account stays, closed, with its activity log: the record of
 * what happened to it.
 *
 * Rows a module keeps per client in tables of its own are not in the lists
 * below. After a merge the AfterClientMerge hook runs (as in WHMCS, with
 * fromUserID and toUserID), so a module moves its own rows there.
 */
class ClientMergeService
{
    public const SETTING = 'ClientMergeEnabled';

    /**
     * What moves, by the label the preview shows: table => column.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const MOVES = [
        'services' => ['services', 'client_id'],
        'addons' => ['service_addons', 'client_id'],
        'domains' => ['domains', 'client_id'],
        'ssl' => ['ssl_orders', 'client_id'],
        'orders' => ['orders', 'client_id'],
        'invoices' => ['invoices', 'client_id'],
        'quotes' => ['quotes', 'client_id'],
        'transactions' => ['transactions', 'client_id'],
        'credits' => ['credits', 'client_id'],
        'billable_items' => ['billable_items', 'client_id'],
        'tickets' => ['tickets', 'client_id'],
        'contacts' => ['contacts', 'client_id'],
        'notes' => ['client_notes', 'client_id'],
        'files' => ['client_files', 'client_id'],
        'emails' => ['emails', 'client_id'],
        'projects' => ['projects', 'client_id'],
    ];

    /**
     * Rows that follow the ones above and are not counted on their own.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const FOLLOWERS = [
        ['service_addon_executions', 'client_id'],
        ['service_data', 'client_id'],
        ['upgrades', 'client_id'],
        ['invoice_items', 'client_id'],
        ['payment_notifications', 'client_id'],
        ['ticket_replies', 'client_id'],
        ['project_messages', 'client_id'],
        ['user_invites', 'client_id'],
    ];

    public static function enabled(): bool
    {
        return Setting::get(self::SETTING, '0') === '1';
    }

    /** Why these two cannot be merged, or null when they can. */
    public function refusal(Client $from, Client $into): ?string
    {
        if ($from->id === $into->id) {
            return 'same';
        }
        if ($into->trashed() || $from->trashed()) {
            return 'deleted';
        }
        // Invoices, credit and transactions are amounts in the account's currency.
        if ((int) $from->currency_id !== (int) $into->currency_id) {
            return 'currency';
        }

        return null;
    }

    /**
     * What a merge of $from would move, with a count per type.
     *
     * @return array<string, int>
     */
    public function preview(Client $from, Client $into): array
    {
        $counts = [];
        foreach (self::MOVES as $label => [$table, $column]) {
            if (Schema::hasTable($table)) {
                $counts[$label] = DB::table($table)->where($column, $from->id)->count();
            }
        }
        $counts['users'] = $from->users()->count();
        $counts['custom_fields'] = $this->customFieldValues($from, $into)->count();

        return $counts;
    }

    /** @return array<string, int> what moved */
    public function merge(Client $from, Client $into, string $by): array
    {
        if ($reason = $this->refusal($from, $into)) {
            throw new \InvalidArgumentException("These accounts cannot be merged ({$reason}).");
        }

        $counts = $this->preview($from, $into);

        DB::transaction(function () use ($from, $into, $by) {
            // The old account's cards stay with it; nothing moved may charge them.
            $cards = PaymentMethod::where('client_id', $from->id)->pluck('id');
            if ($cards->isNotEmpty()) {
                DB::table('services')->where('client_id', $from->id)->whereIn('pay_method_id', $cards)->update(['pay_method_id' => null]);
                DB::table('invoices')->where('client_id', $from->id)->whereIn('pay_method_id', $cards)->update(['pay_method_id' => null]);
            }

            foreach ([...array_values(self::MOVES), ...self::FOLLOWERS] as [$table, $column]) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where($column, $from->id)->update([$column => $into->id]);
                }
            }

            // Custom field values the kept account has no value for. An empty
            // row of its own for the same field goes first.
            foreach ($this->customFieldValues($from, $into)->get() as $value) {
                DB::table('custom_field_values')->where('field_id', $value->field_id)->where('rel_id', $into->id)->delete();
                DB::table('custom_field_values')->where('id', $value->id)->update(['rel_id' => $into->id]);
            }

            // The logins join the kept account with what they could do. Its
            // owner stays its owner; the other account's owner becomes an
            // unrestricted login (permissions null: everything).
            $existing = $into->users()->pluck('users.id')->all();
            foreach ($from->users()->get() as $user) {
                if (! in_array($user->id, $existing, true)) {
                    $into->users()->attach($user->id, ['owner' => false, 'permissions' => $user->pivot->owner ? null : $user->pivot->permissions]);
                }
            }
            $from->users()->detach();
            DB::table('client_sso_tokens')->where('client_id', $from->id)->delete();

            $credit = round((float) $from->credit, 2);
            if ($credit != 0.0) {
                $into->forceFill(['credit' => round((float) $into->credit + $credit, 2)])->save();
            }
            $from->forceFill(['credit' => 0, 'status' => 'closed'])->save();

            ClientNote::create(['client_id' => $from->id, 'admin' => $by, 'note' => "Merged into client #{$into->id}."]);
        });

        $summary = collect($counts)->filter()->map(fn ($n, $type) => "{$type}: {$n}")->implode(', ') ?: 'nothing';
        ActivityLog::log("Client #{$from->id} merged into #{$into->id} ({$summary})", $by, $into->id);
        ActivityLog::log("Client #{$from->id} merged into #{$into->id} ({$summary})", $by, $from->id);

        run_hook('AfterClientMerge', ['from' => $from, 'into' => $into, 'fromUserID' => $from->id, 'toUserID' => $into->id]);

        return $counts;
    }

    /** The client custom field values of $from for fields the kept account has no value in. */
    private function customFieldValues(Client $from, Client $into)
    {
        return DB::table('custom_field_values as v')
            ->join('custom_fields as f', 'f.id', '=', 'v.field_id')
            ->where('f.type', 'client')
            ->where('v.rel_id', $from->id)
            ->whereNotNull('v.value')->where('v.value', '<>', '')
            ->whereNotExists(fn ($q) => $q->from('custom_field_values as k')
                ->whereColumn('k.field_id', 'v.field_id')
                ->where('k.rel_id', $into->id)
                ->whereNotNull('k.value')->where('k.value', '<>', ''))
            ->select('v.id', 'v.field_id');
    }
}
