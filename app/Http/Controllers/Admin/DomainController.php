<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\SyncsDomainData;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Domain;
use App\Models\DomainPricing;
use App\Models\RegistrarSettings;
use App\Services\DomainRegistrarActions;
use App\Services\DomainService;
use App\Services\DomainSyncChanges;
use App\Services\Module\ModuleRegistry;
use App\Services\RdapRegistrationDate;
use App\Support\ListSorting;
use Illuminate\Http\Request;

class DomainController extends Controller
{
    public function index(Request $request)
    {
        $query = Domain::with('client');
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('registrar')) {
            $query->where('registrar', $request->registrar);
        }
        if ($request->filled('search')) {
            $query->where('domain', 'like', "%{$request->search}%");
        }

        // Only the columns the screen offers. Anything else used to be handed
        // to the query builder as written, and a name that is not a column
        // came back from the database as an error the visitor saw as a broken
        // page. The keys are the ones the old sort box sent, so a bookmarked
        // address still sorts; created_at has no heading of its own, being
        // the default order.
        $sorting = ListSorting::for($request, 'domains', [
            'domain' => 'domains.domain',
            'client' => ListSorting::byClientName('domains.client_id'),
            'registration_date' => 'domains.registration_date',
            'expiry_date' => 'domains.expiry_date',
            'status' => 'domains.status',
            'created_at' => 'domains.created_at',
        ]);
        $domains = $sorting->paginate(
            $sorting->apply($query, fn ($q) => $q->orderBy('created_at', 'desc'))->paginate(25)
        );

        $active = $this->activeRegistrarKeys();
        $registrars = Domain::distinct()->pluck('registrar')->filter()
            ->filter(fn ($r) => in_array(strtolower((string) $r), $active, true))
            ->sortBy(fn ($r) => [strtolower((string) $r) === 'manual' ? 0 : 1, strtolower((string) $r)])
            ->values();
        $statuses = ['active', 'pending', 'grace', 'redemption', 'expired', 'cancelled', 'transferred_away'];

        return view('admin.domains.index', compact('domains', 'registrars', 'statuses', 'sorting'));
    }

    /**
     * The registrar module keys that are switched on (Manual by default,
     * every other registrar only once the operator enabled it).
     *
     * @return array<int, string>
     */
    private function activeRegistrarKeys(): array
    {
        $stored = RegistrarSettings::all()->groupBy('registrar');
        $active = [];

        foreach (app(ModuleRegistry::class)->getRegistrarModules() as $name) {
            $settings = ($stored[$name] ?? collect())->pluck('value', 'setting');

            $on = $name === 'manual'
                ? $settings->get('visible', '1') !== '0'
                : $settings->get('visible') === '1';

            if ($on) {
                $active[] = $name;
            }
        }

        return $active;
    }

    public function show(Domain $domain)
    {
        $domain->load('client', 'order');

        // The registrar holds the lock; the value is shown to the operator so
        // the toggle button can reflect reality rather than a stale column.
        $locked = null;
        $module = app(ModuleRegistry::class)->getRegistrarModule((string) $domain->registrar);

        if ($module) {
            try {
                $locked = $module->getLockStatus($domain);
            } catch (\Throwable) {
                $locked = null;
            }
        }

        $registrarOptions = $this->registrarOptions($domain);

        // What staff can do at the registrar on the customer's behalf: the
        // same actions the client area offers, where the registrar can.
        $actions = app(DomainRegistrarActions::class);
        $canToggleLock = $actions->canManageTransferLock($domain);
        $canTogglePrivacy = $actions->privacyModule($domain) !== null;
        $canEditContacts = $actions->contactsModule($domain) !== null;
        $canManageGlue = $actions->glueModule($domain) !== null;

        return view('admin.domains.show', compact('domain', 'locked', 'registrarOptions', 'canToggleLock', 'canTogglePrivacy', 'canEditContacts', 'canManageGlue'));
    }

    /**
     * Correct the billing amounts and the next payment date an operator can
     * change on a domain.
     */
    public function updateBilling(Request $request, Domain $domain)
    {
        $validated = $request->validate([
            'first_payment_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'recurring_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'next_due_date' => ['nullable', 'date'],
        ]);

        $domain->update([
            'first_payment_amount' => $validated['first_payment_amount'] ?? $domain->first_payment_amount,
            'recurring_amount' => $validated['recurring_amount'] ?? $domain->recurring_amount,
            'next_due_date' => $validated['next_due_date'] ?? $domain->next_due_date,
        ]);

        return back()->with('success', __('admin.domains.billing_saved'));
    }

    /**
     * The staff note on a domain: who asked for what, an agreement about the
     * renewal. Kept for staff; no customer page prints it.
     */
    public function updateNotes(Request $request, Domain $domain)
    {
        $validated = $request->validate(['notes' => ['nullable', 'string', 'max:20000']]);

        $domain->update(['notes' => filled($validated['notes'] ?? null) ? $validated['notes'] : null]);

        return back()->with('success', __('admin.domains.notes_saved'));
    }

    /**
     * Remove a domain record from the panel. The name stays registered at the
     * registrar — this deletes only the billing record in PNLCS. The
     * confirmation on the button says so; invoices keep their own history.
     */
    public function destroy(Domain $domain)
    {
        $name = $domain->domain;
        $id = $domain->id;
        $clientId = $domain->client_id;

        $domain->delete();

        ActivityLog::log(
            "Domain {$name} (#{$id}) deleted from the panel",
            auth('admin')->user()?->full_name ?: 'admin',
            $clientId,
        );

        return redirect()->route('admin.domains.index')
            ->with('success', __('admin.domains.deleted', ['domain' => $name]));
    }

    /**
     * The registrar modules this installation has switched on, as select
     * options. Value and label are the module's display name so the stored
     * value stays the same shape the modules themselves write.
     *
     * A domain whose current registrar is no longer active keeps that one
     * value, marked as inactive: otherwise opening the page and saving it
     * unchanged would silently move the domain to whichever active registrar
     * happened to be first in the list.
     *
     * @return array<string, string>
     */
    private function registrarOptions(?Domain $domain = null): array
    {
        $active = array_map('strtolower', $this->activeRegistrarKeys());
        $options = [];

        foreach (app(ModuleRegistry::class)->getRegistrarModules() as $key) {
            if (! in_array(strtolower((string) $key), $active, true)) {
                continue;
            }

            $module = app(ModuleRegistry::class)->getRegistrarModule($key);
            $name = $module ? $module->getModuleName() : ucfirst($key);
            $options[$name] = $name;
        }

        $current = trim((string) $domain?->registrar);
        if ($current !== '' && ! $this->hasOption($options, $current)) {
            $module = app(ModuleRegistry::class)->getRegistrarModule($current);
            $name = $module ? $module->getModuleName() : $current;
            $options[$name] = $name.' ('.__('common.status.inactive').')';
        }

        ksort($options);

        return $options;
    }

    /** Whether a select option already carries this registrar name, any case. */
    private function hasOption(array $options, string $registrar): bool
    {
        foreach (array_keys($options) as $name) {
            if (strcasecmp((string) $name, $registrar) === 0) {
                return true;
            }
        }

        return false;
    }

    public function updateRegistrar(Request $request, Domain $domain)
    {
        $allowed = array_keys($this->registrarOptions($domain));

        $request->validate([
            'registrar' => ['required', 'string', \Illuminate\Validation\Rule::in($allowed)],
        ]);

        $domain->update(['registrar' => $request->input('registrar')]);

        return back()->with('success', __('admin.domains.registrar_updated'));
    }

    /**
     * Move the domain to another client account, for a customer who sold it
     * or keeps it under another account. Nothing changes at the registry; the
     * WHOIS contact is the new owner's to update.
     *
     * Refused while an unpaid invoice carries the domain: it would stay with
     * the old account and renew a domain that is no longer theirs.
     */
    public function move(Request $request, Domain $domain)
    {
        $target = trim((string) $request->validate(['client' => 'required|string|max:255'])['client']);
        $client = ctype_digit($target)
            ? \App\Models\Client::find((int) $target)
            : \App\Models\Client::where('email', $target)->first();

        if (! $client) {
            return back()->withErrors(['client' => __('admin.domains.move_no_client')]);
        }
        $mover = app(\App\Services\DomainMove::class);
        $problem = $mover->problem($domain, $client);
        if ($problem === 'same_client') {
            return back()->withErrors(['client' => __('admin.domains.move_same_client')]);
        }
        if ($problem === 'open_invoice') {
            return back()->with('error', __('admin.domains.move_open_invoice'));
        }

        $mover->move($domain, $client, auth('admin')->user()?->username);

        return back()->with('success', __('admin.domains.moved', ['client' => $client->full_name ?: $client->email]));
    }

    /**
     * Pull authoritative state (expiry, status, nameservers, lock) back from
     * the registrar. Only registrars that implement SyncsDomainData can do it.
     */
    public function sync(Domain $domain)
    {
        $module = app(ModuleRegistry::class)->getRegistrarModule((string) $domain->registrar);

        if (! $module instanceof SyncsDomainData) {
            return back()->with('error', __('admin.domains.sync_unavailable'));
        }

        try {
            $result = $module->syncDomain($domain);
        } catch (\Throwable $e) {
            $domain->update([
                'last_sync_at' => now(),
                'last_sync_status' => 'error',
            ]);

            return back()->with('error', $e->getMessage());
        }

        if (! ($result['success'] ?? false)) {
            $domain->update([
                'last_sync_at' => now(),
                'last_sync_status' => 'error',
            ]);

            return back()->with('error', $result['message'] ?? __('admin.domains.sync_failed'));
        }

        // The same rule as the nightly domains:sync: the registry's expiry
        // and status, and a due date that only follows the expiry while it
        // was following it. This button used to put the due date 14 days
        // before every expiry it read, overriding a due date billing had set.
        $changes = DomainSyncChanges::between($domain, $result) + [
            'last_sync_at' => now(),
            'last_sync_status' => 'ok',
        ];

        // Fill a missing registration date: the registrar's own view first
        // (free), RDAP as the fallback for TLDs the registrar does not date.
        if (! $domain->registration_date && empty($changes['registration_date'])) {
            $date = app(RdapRegistrationDate::class)->forMissing($domain);
            if ($date) {
                $changes['registration_date'] = $date;
            }
        }

        $domain->update($changes);

        return back()->with('success', __('admin.domains.synced'));
    }

    public function renew(Request $request, Domain $domain)
    {
        $years = max(1, (int) $request->input('years', 1));

        app(DomainService::class)->renewDomain($domain, $years);

        return back()->with('success', __('admin.domains.renewed', ['domain' => $domain->domain]));
    }

    /**
     * Send a paid domain whose registration or transfer did not go through to
     * its registrar again, once whatever stopped it has been put right.
     */
    public function retryRegistration(Domain $domain)
    {
        if (! $domain->awaitsRegistration()) {
            return back()->with('error', __('admin.domains.register_retry_unavailable'));
        }

        $transfer = $domain->isTransfer();
        // A transfer with no code on file is not sent: it is left to be
        // started by hand, as the order leaves it. Saying "started" for it
        // told staff the registrar had it.
        $leftForHand = $transfer
            && trim((string) $domain->epp_code) === ''
            && DomainPricing::transferNeedsAuthCode((string) $domain->domain);
        $reason = app(\App\Services\OrderService::class)->retryDomainRegistration($domain);

        if ($reason !== null) {
            return back()->with('error', __($transfer ? 'admin.domains.transfer_retry_failed' : 'admin.domains.register_retry_failed', ['reason' => $reason]));
        }

        if ($leftForHand) {
            return back()->with('warning', __('admin.domains.transfer_retry_no_code', ['domain' => $domain->domain]));
        }

        return back()->with('success', __($transfer ? 'admin.domains.transfer_retried' : 'admin.domains.register_retried', ['domain' => $domain->domain]));
    }

    public function updateNameservers(Request $request, Domain $domain)
    {
        $request->validate([
            'ns' => 'required|array|min:2',
            'ns.*' => 'required|string|max:255',
        ]);

        $result = app(DomainService::class)->updateNameservers($domain, array_values($request->input('ns')));

        if (! ($result['success'] ?? false)) {
            return back()->with('error', $result['message'] ?? __('admin.domains.ns_update_failed'));
        }

        return back()->with('success', __('admin.domains.ns_updated'));
    }

    public function toggleLock(Domain $domain)
    {
        $module = app(ModuleRegistry::class)->getRegistrarModule((string) $domain->registrar);

        // A module that cannot change the lock at the registry must not report
        // a change it did not make (see CannotManageTransferLock).
        if (! $module || ! app(DomainRegistrarActions::class)->canManageTransferLock($domain)) {
            return back()->with('error', __('admin.domains.lock_unavailable'));
        }

        try {
            $locked = $module->getLockStatus($domain);
            $ok = $module->toggleLock($domain, ! $locked);
        } catch (\Throwable) {
            $ok = false;
        }

        if (! $ok) {
            return back()->with('error', __('admin.domains.lock_failed'));
        }

        return back()->with('success', $locked ? __('admin.domains.unlocked') : __('admin.domains.locked'));
    }

    public function toggleAutoRenew(Domain $domain)
    {
        $payment = $domain->payment_method === 'none' ? 'banktransfer' : 'none';
        $domain->update(['payment_method' => $payment]);

        return back()->with('success', $payment !== 'none' ? __('admin.domains.autorenew_on') : __('admin.domains.autorenew_off'));
    }

    public function getEppCode(Domain $domain)
    {
        $module = app(ModuleRegistry::class)->getRegistrarModule((string) $domain->registrar);

        if (! $module) {
            return back()->with('error', __('admin.domains.epp_unavailable'));
        }

        try {
            $code = $module->getEPPCode($domain);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('epp_code', $code);
    }

    /**
     * Switch WHOIS privacy at the registrar for the customer. Unlike the
     * client area, staff may switch on privacy that is sold for the
     * extension; turning paid privacy off still stops charging for it.
     */
    public function togglePrivacy(Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->privacyModule($domain)) {
            return back()->with('error', __('client.domains.privacy_unavailable'));
        }

        $enable = ! $domain->id_protection;
        $result = $actions->setPrivacy($domain, $enable);
        if (! $result['success']) {
            return back()->with('error', trim(__('admin.domains.privacy_failed').' '.$result['message']));
        }

        return back()->with('success', $enable ? __('admin.domains.privacy_on') : __('admin.domains.privacy_off'));
    }

    public function contacts(Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->contactsModule($domain)) {
            return redirect()->route('admin.domains.show', $domain)->with('error', __('client.domains.contacts_unavailable'));
        }

        ['contact' => $contact, 'fromProfile' => $fromProfile] = $actions->contact($domain);
        $countries = \App\Support\Countries::all();

        return view('admin.domains.contacts', compact('domain', 'contact', 'fromProfile', 'countries'));
    }

    public function updateContacts(Request $request, Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->contactsModule($domain)) {
            return redirect()->route('admin.domains.show', $domain)->with('error', __('client.domains.contacts_unavailable'));
        }

        $result = $actions->saveContact($domain, $request->validate(DomainRegistrarActions::contactRules()));
        if (! $result['success']) {
            return back()->withInput()->with('error', trim(__('client.domains.contacts_failed').' '.$result['message']));
        }

        return redirect()->route('admin.domains.show', $domain)->with('success', __('client.domains.contacts_saved'));
    }

    public function glue(Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('admin.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
        }

        $hosts = $actions->glueHosts($domain);

        return view('admin.domains.glue', compact('domain', 'hosts'));
    }

    public function saveGlue(Request $request, Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('admin.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
        }

        $v = $request->validate([
            'host' => ['required', 'string', 'max:100'],
            'ipv4' => ['required', 'ip', 'ipv4'],
            'ipv6' => ['nullable', 'ip', 'ipv6'],
        ]);

        $host = $actions->glueHost($domain, $v['host']);
        if ($host === null) {
            return back()->withInput()->withErrors(['host' => __('client.domains.glue_host_invalid', ['domain' => $domain->domain])]);
        }

        $result = $actions->saveGlue($domain, $host, [$v['ipv4'], $v['ipv6'] ?? null]);
        if (! $result['success']) {
            return back()->withInput()->with('error', trim(__('client.domains.glue_failed').' '.$result['message']));
        }

        return redirect()->route('admin.domains.glue', $domain)->with('success', __('client.domains.glue_saved', ['host' => $host]));
    }

    public function deleteGlue(Request $request, Domain $domain)
    {
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('admin.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
        }

        $host = $actions->glueHost($domain, (string) $request->validate(['host' => 'required|string|max:100'])['host']);
        if ($host === null) {
            abort(422);
        }

        $result = $actions->deleteGlue($domain, $host);

        return redirect()->route('admin.domains.glue', $domain)->with(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? __('client.domains.glue_deleted', ['host' => $host]) : trim(__('client.domains.glue_failed').' '.$result['message'])
        );
    }
}
