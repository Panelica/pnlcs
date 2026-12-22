<?php

namespace App\Http\Controllers\Client;

use App\Contracts\CannotManageTransferLock;
use App\Contracts\RegistrarModuleInterface;
use App\Http\Controllers\Concerns\ResolvesClient;
use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Services\DomainRegistrarActions;
use App\Services\DomainService;
use App\Services\Module\ModuleRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DomainController extends Controller
{
    use ResolvesClient;

    public function index(Request $request)
    {
        $sort = in_array($request->query('sort'), ['name', 'expiry'], true)
            ? $request->query('sort')
            : 'expiry';
        $dir = strtolower((string) $request->query('dir')) === 'desc' ? 'desc' : 'asc';

        $domains = Domain::where('client_id', $this->getClientId())
            ->when($sort === 'name', fn ($q) => $q
                ->orderByRaw('domains.domain IS NULL')
                ->orderBy('domains.domain', $dir)
                ->orderBy('domains.id'))
            ->when($sort === 'expiry', fn ($q) => $q
                ->orderByRaw('domains.expiry_date IS NULL')
                ->orderBy('domains.expiry_date', $dir)
                ->orderBy('domains.id'))
            ->paginate(25)
            ->withQueryString();

        // Domains other accounts have offered to this one.
        $incomingMoves = \App\Models\DomainMoveRequest::with('domain', 'fromClient')
            ->where('to_client_id', $this->getClientId())->open()->get();

        return view('client.domains.index', compact('domains', 'incomingMoves', 'sort', 'dir'));
    }

    public function transfer(Request $request)
    {
        $domain = $request->query('domain', '');

        return view('client.domains.transfer', compact('domain'));
    }

    public function show(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        // The registrar holds the lock. The page used to read it off the status
        // column, comparing against a value nothing writes, so it always said
        // unlocked however many times the customer had locked it.
        $locked = null;
        $module = $this->registrarFor($domain);

        // A registrar with no transfer-lock control (CannotManageTransferLock)
        // must not claim a state it cannot read: null is shown as "unknown",
        // which is what this really is.
        if ($module && ! $module instanceof CannotManageTransferLock) {
            try {
                $locked = $module->getLockStatus($domain);
            } catch (\Throwable $e) {
                Log::warning("Lock status lookup failed for {$domain->domain}: {$e->getMessage()}");
            }
        }

        // The hosting accounts this domain can be set up on, and where it
        // already is. One panel call per account; customers have one or two.
        $hosting = app(\App\Services\DomainHosting::class);
        $hostings = $hosting->candidates($this->getClientId())->map(fn ($service) => [
            'service' => $service,
            'nameservers' => $hosting->nameserversFor($service, $domain),
            'set_up' => $hosting->isSetUp($service, $domain),
        ]);

        // In redemption, with a restore price set for the extension.
        $restore = app(\App\Services\DomainRestoreService::class);
        $restoreAmount = $restore->offered($domain)
            ? round((float) $domain->recurring_amount + (float) $restore->restorePrice($domain), 2) : null;

        // Whether the customer can switch WHOIS privacy from here.
        // Where privacy is sold, a domain that was bought without it cannot
        // switch it on here for free; it can still switch it off.
        $canTogglePrivacy = $module instanceof \App\Contracts\ManagesWhoisPrivacy && strtolower((string) $domain->status) === 'active'
            && ($domain->id_protection || app(DomainRegistrarActions::class)->privacyPrice($domain) <= 0);

        // Whether the registrar lets the customer change the WHOIS contact.
        $canEditContacts = $module instanceof \App\Contracts\ManagesDomainContacts && strtolower((string) $domain->status) === 'active';

        // Whether the registrar lets the customer manage glue records.
        $canManageGlue = $module instanceof \App\Contracts\ManagesChildNameservers && strtolower((string) $domain->status) === 'active';

        // Whether the registrar keeps a DNS zone the customer can edit here.
        $canManageDns = app(DomainRegistrarActions::class)->dnsModule($domain) !== null;

        // An offer of this domain to another account, while it waits.
        $outgoingMove = \App\Models\DomainMoveRequest::with('toClient')->where('domain_id', $domain->id)->open()->first();

        return view('client.domains.show', compact('domain', 'locked', 'hostings', 'restoreAmount', 'canTogglePrivacy', 'canEditContacts', 'canManageGlue', 'canManageDns', 'outgoingMove'));
    }

    /**
     * Set the domain up on one of the customer's hosting accounts and point its
     * nameservers there, in one step. Contributed by ENA Hosting.
     */
    public function attachToHosting(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $request->validate(['service_id' => 'nullable|integer']);

        $hosting = app(\App\Services\DomainHosting::class);
        $candidates = $hosting->candidates($this->getClientId());
        $service = $request->filled('service_id')
            ? $candidates->firstWhere('id', (int) $request->service_id)
            : $candidates->first();

        $back = redirect()->route('client.domains.show', $domain);

        if (! $service) {
            return $back->with('error', __('client.domains.attach_no_hosting'));
        }

        $result = $hosting->attach($service, $domain);

        return match ($result['stage']) {
            'done' => $back->with('success', __('client.domains.attach_success')),
            'none' => $back->with('success', __('client.domains.attach_success_no_ns')),
            'nameservers' => $back->with('error', __('client.domains.attach_ok_ns_failed', ['reason' => $result['message']])),
            default => $back->with('error', __('client.domains.attach_failed', ['reason' => $result['message']])),
        };
    }

    public function updateNameservers(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $request->validate([
            'ns1' => 'required|string|max:255',
            'ns2' => 'required|string|max:255',
            'ns3' => 'nullable|string|max:255',
            'ns4' => 'nullable|string|max:255',
            'ns5' => 'nullable|string|max:255',
        ]);

        $nameservers = array_filter([
            'ns1' => $request->ns1,
            'ns2' => $request->ns2,
            'ns3' => $request->ns3,
            'ns4' => $request->ns4,
            'ns5' => $request->ns5,
        ]);

        // r132-client: through the service, which tells the registrar. Writing
        // the column here reported success for a change the registry never saw.
        $result = app(DomainService::class)->updateNameservers($domain, $nameservers);

        if (! $result['success']) {
            return redirect()->route('client.domains.show', $domain)
                ->with('error', $result['message']);
        }

        return redirect()->route('client.domains.show', $domain)
            ->with('success', __('messages.success.nameservers_updated'));
    }

    public function toggleLock(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $module = $this->registrarFor($domain);

        // No module, or one whose registry has no lock control: there is
        // nothing to toggle, so do not report a change that never happened.
        if (! $module || $module instanceof CannotManageTransferLock) {
            return redirect()->route('client.domains.show', $domain)
                ->with('error', __('client.domains.lock_unavailable'));
        }

        try {
            // The registrar holds the lock, not us. Writing it into the status
            // column lost what the domain actually was — and unlocking set it
            // back to active, which put an expired domain in front of the
            // renewal generator.
            $locked = $module->getLockStatus($domain);
            $ok = $module->toggleLock($domain, ! $locked);
        } catch (\Throwable $e) {
            Log::error("Domain lock toggle failed for {$domain->domain}: {$e->getMessage()}");
            $ok = false;
        }

        if (! $ok) {
            return redirect()->route('client.domains.show', $domain)
                ->with('error', __('client.domains.lock_failed'));
        }

        return redirect()->route('client.domains.show', $domain)
            ->with('success', $locked ? __('messages.success.domain_unlocked') : __('messages.success.domain_locked'));
    }

    /**
     * Switch WHOIS privacy on or off at the registrar, and record it once the
     * registrar has done it. The page showed the setting but nothing could
     * change it.
     */
    public function togglePrivacy(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $actions = app(DomainRegistrarActions::class);
        if (! $actions->privacyModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.privacy_unavailable'));
        }

        $enable = ! $domain->id_protection;
        if ($enable && $actions->privacyPrice($domain) > 0) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.privacy_sold'));
        }

        if (! $actions->setPrivacy($domain, $enable)['success']) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.privacy_failed'));
        }

        return redirect()->route('client.domains.show', $domain)
            ->with('success', $enable ? __('client.domains.privacy_on') : __('client.domains.privacy_off'));
    }

    /**
     * The WHOIS contact form: what the registry holds, or the customer's
     * profile when it cannot be read.
     */
    public function contacts(Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->contactsModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.contacts_unavailable'));
        }

        ['contact' => $contact, 'fromProfile' => $fromProfile] = $actions->contact($domain);
        $countries = \App\Support\Countries::all();

        return view('client.domains.contacts', compact('domain', 'contact', 'fromProfile', 'countries'));
    }

    public function updateContacts(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->contactsModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.contacts_unavailable'));
        }

        $result = $actions->saveContact($domain, $request->validate(DomainRegistrarActions::contactRules()));

        if (! $result['success']) {
            return back()->withInput()->with('error', trim(__('client.domains.contacts_failed').' '.$result['message']));
        }

        return redirect()->route('client.domains.show', $domain)->with('success', __('client.domains.contacts_saved'));
    }

    public function glue(Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
        }

        $hosts = $actions->glueHosts($domain);

        return view('client.domains.glue', compact('domain', 'hosts'));
    }

    /** Add a glue record, or change the addresses of one that exists. */
    public function saveGlue(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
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

        return redirect()->route('client.domains.glue', $domain)->with('success', __('client.domains.glue_saved', ['host' => $host]));
    }

    public function deleteGlue(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->glueModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.glue_unavailable'));
        }

        $host = $actions->glueHost($domain, (string) $request->validate(['host' => 'required|string|max:100'])['host']);
        if ($host === null) {
            abort(422);
        }

        $result = $actions->deleteGlue($domain, $host);

        return redirect()->route('client.domains.glue', $domain)->with(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? __('client.domains.glue_deleted', ['host' => $host]) : trim(__('client.domains.glue_failed').' '.$result['message'])
        );
    }

    /**
     * The registrar's DNS zone for a domain with no hosting behind it. The
     * records live at the registrar; nothing here is stored in the panel.
     */
    public function dns(Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! ($module = $actions->dnsModule($domain))) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.dns_unavailable'));
        }

        $records = $actions->dnsRecords($domain);
        $types = $module->dnsRecordTypes();

        return view('client.domains.dns', compact('domain', 'records', 'types'));
    }

    public function storeDns(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! ($module = $actions->dnsModule($domain))) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.dns_unavailable'));
        }

        $type = strtoupper((string) $request->input('type'));
        $v = $request->validate([
            'type' => ['required', 'string', \Illuminate\Validation\Rule::in($module->dnsRecordTypes())],
            'name' => ['nullable', 'string', 'max:255'],
            'content' => DomainRegistrarActions::dnsContentRules($type),
            'ttl' => ['required', 'integer', 'min:60', 'max:86400'],
            'priority' => [in_array($type, ['MX', 'SRV'], true) ? 'required' : 'nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $name = $actions->dnsName($domain, $v['name'] ?? '');
        if ($name === null) {
            return back()->withInput()->withErrors(['name' => __('client.domains.dns_name_invalid', ['domain' => $domain->domain])]);
        }

        $result = $actions->createDnsRecord($domain, $type, $name, $v['content'], (int) $v['ttl'], isset($v['priority']) ? (int) $v['priority'] : null);
        if (! $result['success']) {
            return back()->withInput()->with('error', trim(__('client.domains.dns_failed').' '.$result['message']));
        }

        return redirect()->route('client.domains.dns', $domain)->with('success', __('client.domains.dns_saved'));
    }

    public function updateDns(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->dnsModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.dns_unavailable'));
        }

        $type = strtoupper((string) $request->input('type'));
        $v = $request->validate([
            'record_id' => ['required', 'string', 'max:2048'],
            'type' => ['required', 'string', 'max:10'],
            'content' => DomainRegistrarActions::dnsContentRules($type),
            'ttl' => ['required', 'integer', 'min:60', 'max:86400'],
            'priority' => [in_array($type, ['MX', 'SRV'], true) ? 'required' : 'nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $result = $actions->updateDnsRecord($domain, $v['record_id'], $v['content'], (int) $v['ttl'], isset($v['priority']) ? (int) $v['priority'] : null);

        return redirect()->route('client.domains.dns', $domain)->with(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? __('client.domains.dns_saved') : trim(__('client.domains.dns_failed').' '.$result['message'])
        );
    }

    public function destroyDns(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->dnsModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.dns_unavailable'));
        }

        $result = $actions->deleteDnsRecord($domain, (string) $request->validate(['record_id' => 'required|string|max:2048'])['record_id']);

        return redirect()->route('client.domains.dns', $domain)->with(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? __('client.domains.dns_deleted') : trim(__('client.domains.dns_failed').' '.$result['message'])
        );
    }

    /**
     * Point the domain at the registrar's DNS, on the customer's own click:
     * it takes the domain away from whatever answers for it now.
     */
    public function useRegistrarDns(Domain $domain)
    {
        $this->authorizeClientDomain($domain);
        $actions = app(DomainRegistrarActions::class);
        if (! $actions->dnsModule($domain)) {
            return redirect()->route('client.domains.show', $domain)->with('error', __('client.domains.dns_unavailable'));
        }

        $result = $actions->useRegistrarDns($domain);

        return redirect()->route('client.domains.dns', $domain)->with(
            $result['success'] ? 'success' : 'error',
            $result['success']
                ? __('client.domains.dns_ns_switched', ['nameservers' => implode(', ', $result['nameservers'])])
                : trim(__('client.domains.dns_failed').' '.$result['message'])
        );
    }

    /**
     * Renew now: raise the renewal invoice for this domain without waiting
     * for the nightly run. Paying it renews the name at the registrar
     * (RenewOnPaymentListener).
     */
    public function renew(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        if (strtolower((string) $domain->status) !== 'active' || (float) $domain->recurring_amount <= 0) {
            return back()->with('error', __('client.domains.renew_not_available'));
        }

        $open = \App\Models\Invoice::where('client_id', $domain->client_id)->outstanding()
            ->whereHas('items', fn ($q) => $q->where('type', 'Domain')->where('rel_id', $domain->id))
            ->latest('id')->first();

        $invoice = $open ?? app(\App\Services\InvoiceGenerationService::class)->generateForDomain($domain);

        if (! $invoice) {
            return back()->with('error', __('client.domains.renew_not_available'));
        }

        return redirect()->route('client.invoices.show', $invoice);
    }

    /**
     * Renew several domains on one invoice. Each must be the customer's own,
     * active and priced, like the single renewal; one already on an open
     * invoice is left there rather than billed twice.
     */
    public function renewMany(Request $request)
    {
        $ids = $request->validate([
            'domain_ids' => 'required|array|min:1|max:100',
            'domain_ids.*' => 'integer',
        ])['domain_ids'];

        $domains = Domain::where('client_id', $this->getClientId())->whereIn('id', $ids)->get();
        if ($domains->count() !== count(array_unique($ids))) {
            abort(403, __('messages.error.domain_not_yours'));
        }

        $renewable = $domains->filter(fn (Domain $d) => strtolower((string) $d->status) === 'active' && (float) $d->recurring_amount > 0);
        $billed = \App\Models\InvoiceItem::where('type', 'Domain')->whereIn('rel_id', $renewable->pluck('id'))
            ->whereHas('invoice', fn ($q) => $q->outstanding())->pluck('rel_id')->all();
        $toBill = $renewable->reject(fn (Domain $d) => in_array($d->id, $billed, true));

        if ($toBill->isEmpty()) {
            return $billed !== []
                ? redirect()->route('client.invoices.index')->with('info', __('client.domains.renew_many_already_billed'))
                : back()->with('error', __('client.domains.renew_not_available'));
        }

        $invoice = app(\App\Services\InvoiceGenerationService::class)->generateForDomains($toBill->first()->client, $toBill->values()->all());
        if (! $invoice) {
            return back()->with('error', __('client.domains.renew_not_available'));
        }

        $skipped = $domains->count() - $toBill->count();

        return redirect()->route('client.invoices.show', $invoice)
            ->with('success', $skipped > 0 ? __('client.domains.renew_many_some_skipped', ['count' => $skipped]) : __('client.domains.renew_many_done'));
    }

    /**
     * Restore a domain from the redemption period: raise (or reopen) the
     * invoice for the renewal plus the extension's restore price.
     */
    public function restore(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $invoice = app(\App\Services\DomainRestoreService::class)->invoiceFor($domain);
        if (! $invoice) {
            return back()->with('error', __('client.domains.restore_not_available'));
        }

        return redirect()->route('client.invoices.show', $invoice);
    }

    public function toggleAutoRenew(Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $payment = $domain->payment_method === 'none' ? 'banktransfer' : 'none';
        $domain->update(['payment_method' => $payment]);

        // A translated word, not the raw English one: this sentence is shown to
        // the customer in their own language, and ':state' was being filled with
        // "enabled" regardless of locale.
        $state = $payment !== 'none'
            ? __('client.status.enabled')
            : __('client.status.disabled');

        return redirect()->route('client.domains.show', $domain)
            ->with('success', __('messages.success.auto_renew_toggled', ['state' => $state]));
    }

    public function getEppCode(Request $request, Domain $domain)
    {
        $this->authorizeClientDomain($domain);

        $module = $this->registrarFor($domain);
        $eppCode = null;

        if ($module) {
            try {
                // An md5 of the domain name and its row id is not a transfer
                // code. No registrar would have accepted it.
                $eppCode = trim($module->getEPPCode($domain)) ?: null;
            } catch (\Throwable $e) {
                Log::error("EPP code lookup failed for {$domain->domain}: {$e->getMessage()}");
            }
        }

        // The page uses a plain link, so a browser gets the code back on the
        // domain page. A caller that asks for JSON still gets JSON: the endpoint
        // answered that way before and there is no reason to take it away.
        if ($request->wantsJson()) {
            return response()->json([
                'epp_code' => $eppCode ?? __('messages.info.contact_support_for_epp'),
            ]);
        }

        if (! $eppCode) {
            return redirect()->route('client.domains.show', $domain)
                ->with('error', __('messages.info.contact_support_for_epp'));
        }

        return redirect()->route('client.domains.show', $domain)
            ->with('epp_code', $eppCode);
    }

    private function registrarFor(Domain $domain): ?RegistrarModuleInterface
    {
        if (! filled($domain->registrar)) {
            return null;
        }

        return app(ModuleRegistry::class)->getRegistrarModule((string) $domain->registrar);
    }

    private function authorizeClientDomain(Domain $domain): void
    {
        if ($domain->client_id !== $this->getClientId()) {
            abort(403, __('messages.error.domain_not_yours'));
        }
    }
}
