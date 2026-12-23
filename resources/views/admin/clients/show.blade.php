@extends('admin.layouts.app')
@section('title', '#' . $client->id . ' - ' . $client->full_name)
@section('content')
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>#{{ $client->id }} - {{ $client->full_name }}</h1>
    <div style="display:flex;gap:6px;align-items:center;">
                <form method="POST" action="{{ route('admin.clients.impersonate', $client) }}" style="display:inline;">
            @csrf
            <button type="submit" class="btn btn-warning btn-sm" onclick="return pnConfirm(event, @js(__('admin.clients.confirm_login_as')))">
                {{ __('admin.clients.login_as_client') }}
            </button>
        </form>
        <a href="{{ route('admin.clients.edit', $client) }}" class="btn btn-primary btn-sm">{{ __('admin.clients.edit_client_btn') }}</a>
        <form method="POST" action="{{ route('admin.clients.personal-data', $client) }}" style="display:inline;" title="{{ __('admin.clients.personal_data_hint') }}">
            @csrf
            <button type="submit" class="btn btn-default btn-sm">{{ __('admin.clients.personal_data') }}</button>
        </form>
        <a href="{{ route('admin.clients.index') }}" class="btn btn-default btn-sm">{{ __('common.actions.close') }}</a>
        @if(\App\Services\ClientMergeService::enabled() && auth('admin')->user()?->hasPermission('delete_clients'))
        <a href="{{ route('admin.clients.merge', $client) }}" class="btn btn-default btn-sm">{{ __('admin.clients.merge_button') }}</a>
        @endif
        <form method="POST" action="{{ route('admin.clients.destroy', $client) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.clients.confirm_delete')))">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm">{{ __('common.actions.delete') }}</button>
        </form>
    </div>
</div>

{{-- Info Bar --}}
<div class="card" style="margin-bottom:15px;">
    <div class="card-body" style="padding:10px 15px;display:flex;align-items:center;gap:20px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:8px;">
            <strong style="font-size:13px;">{{ __('admin.clients.status') }}:</strong>
            <span class="badge-{{ strtolower($client->status->value) }}">{{ status_label($client->status->value) }}</span>
        </div>
        <div style="display:flex;align-items:center;gap:8px;">
            <strong style="font-size:13px;">{{ __('admin.clients.credit_balance') }}:</strong>
            <span style="color:#3c763d;font-weight:600;">{{ money_fmt($client->credit) }}</span>
            @if(auth('admin')->user()?->hasPermission('manage_invoices'))<a href="{{ route('admin.clients.credit', $client) }}" style="font-size:12px;">{{ __('admin.clients.credit_manage') }}</a>@endif
        </div>
        <div style="display:flex;align-items:center;gap:8px;">
            <strong style="font-size:13px;">{{ __('admin.clients.tax_exempt') }}:</strong>
            <span style="font-size:13px;">{{ $client->tax_exempt ? 'Yes' : 'No' }}</span>
        </div>
        @if($cardRequestOffered || $storedCardCount > 0)
        <div style="display:flex;align-items:center;gap:8px;">
            <strong style="font-size:13px;">{{ __('admin.clients.stored_cards') }}:</strong>
            <span style="font-size:13px;">{{ $storedCardCount }}</span>
            @if($cardRequestOffered && auth('admin')->user()?->hasPermission('edit_clients'))
            <form method="POST" action="{{ route('admin.clients.card-request', $client) }}" style="display:inline;">
                @csrf
                <button type="submit" class="btn btn-default btn-sm" title="{{ __('admin.clients.card_request_hint') }}" onclick="return pnConfirm(event, @js(__('admin.clients.card_request_confirm', ['email' => $client->email])))">{{ __('admin.clients.card_request') }}</button>
            </form>
            @endif
        </div>
        @endif
    </div>
</div>

{{-- Stats Row: each card jumps to its tab on the same page. --}}
<div style="display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-bottom:15px;">
    <a class="stat-card" href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'services']) }}" style="text-decoration:none;color:inherit;display:block;"><div class="stat-value">{{ $serviceCount }}</div><div class="stat-label">{{ __('admin.clients.services') }}</div></a>
    <a class="stat-card" href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'domains']) }}" style="text-decoration:none;color:inherit;display:block;"><div class="stat-value">{{ $domainCount }}</div><div class="stat-label">{{ __('admin.clients.domains') }}</div></a>
    <a class="stat-card" href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'invoices']) }}" style="text-decoration:none;color:inherit;display:block;"><div class="stat-value">{{ $invoiceCount }}</div><div class="stat-label">{{ __('admin.clients.invoices') }}</div></a>
    <a class="stat-card" href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'tickets']) }}" style="text-decoration:none;color:inherit;display:block;"><div class="stat-value">{{ $ticketCount }}</div><div class="stat-label">{{ __('admin.clients.tickets') }}</div></a>
    {{-- The total of the client's unpaid invoices. Red only when something is
         owed: red at zero read as an "UNPAID" status on a client who owed
         nothing. Jumps to the invoices tab, where the unpaid rows live. --}}
    @php $owes = (float) $unpaidInvoices > 0.009; @endphp
    <a class="stat-card" href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'invoices']) }}" style="text-decoration:none;color:inherit;display:block;@if($owes)border-color:#d9534f;@endif"><div class="stat-value" @if($owes) style="color:#d9534f;" @endif>{{ money_fmt($unpaidInvoices) }}</div><div class="stat-label">{{ __('admin.clients.unpaid_invoices') }}</div></a>
</div>

{{-- Tab Navigation --}}
@php
$tabs = ['summary'=>__('admin.clients.tab_summary'),'services'=>__('admin.clients.tab_services'),'domains'=>__('admin.clients.tab_domains'),'invoices'=>__('admin.clients.tab_invoices'),'tickets'=>__('admin.clients.tab_tickets'),'contacts'=>__('admin.clients.tab_contacts'),'users'=>__('admin.clients.tab_users'),'notes'=>__('admin.clients.tab_notes'),'log'=>__('admin.clients.tab_log')];
@endphp
<div style="border-bottom:2px solid #ddd;margin-bottom:15px;display:flex;gap:0;">
    @foreach($tabs as $key => $label)
    <a href="{{ route('admin.clients.show', ['client' => $client, 'tab' => $key]) }}"
       style="padding:8px 16px;font-size:13px;text-decoration:none;border-bottom:3px solid transparent;margin-bottom:-2px;
              {{ $tab === $key ? 'border-bottom-color:#337ab7;color:#337ab7;font-weight:600;' : 'color:#555;' }}">
        {{ $label }}
    </a>
    @endforeach
</div>

{{-- Tab Content --}}
@if($tab === 'summary')
<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:15px;">

    {{-- Column 1 --}}
    <div>
        {{-- Client information and billing identity in one place. The trade
             title, tax office, tax or national number and address sit together,
             copyable in one click. A gap is pointed out here, before the
             invoice is written, not while. --}}
        @php
            $identityType = $client->client_type;
            $identityGaps = $client->missingBillingIdentity();
            $copyLines = [$client->full_name];
            if ($identityType) {
                $copyLines[] = __('admin.clients.billing_type').': '.__('admin.clients.billing_type_'.($identityType === 'company' ? 'company' : 'individual'));
            }
            if ($identityType === 'company') {
                $copyLines[] = __('admin.clients.company').': '.($client->company_name ?: '');
                $copyLines[] = __('admin.clients.billing_tax_office').': '.($client->tax_office ?: '');
                $copyLines[] = __('common.form.tax_id').': '.($client->tax_id ?: '');
            }
            if ($identityType === 'individual') {
                $copyLines[] = __('admin.clients.billing_national_id').': '.($client->national_id ?: '');
            }
            $copyLines[] = trim(($client->address1 ?: '').' '.($client->city ?: '').' '.($client->postcode ?: '').' '.($client->country ?: ''));
            $copyLines[] = $client->full_phone;
            $copyLines[] = $client->email;
            $copyText = implode("\n", array_filter($copyLines));
            $addressCopy = trim(($client->address1 ?: '').' '.($client->city ?: '').($client->state ? ', '.$client->state : '').' '.($client->postcode ?: '').' '.($client->country ?: ''));
        @endphp
        <div class="panel">
            <div class="panel-heading panel-primary">{{ __('admin.clients.client_information') }}</div>
            <div class="panel-body">
                @if($identityGaps)
                    <div style="padding:8px 10px;background:#fcf8e3;border:1px solid #faebcc;border-radius:4px;color:#8a6d3b;font-size:12px;margin-bottom:10px;">
                        {{ __('admin.clients.billing_missing', ['fields' => implode(', ', \App\Support\BillingIdentity::labels($identityGaps))]) }}
                    </div>
                @endif
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr><td style="padding:5px 0;color:#777;width:40%;">{{ __('admin.clients.name') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;font-weight:600;"><span>{{ $client->full_name }}</span><x-copy-value :value="$client->full_name" /></div></td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.billing_type') }}</td><td style="padding:5px 0;">{{ $identityType ? __('admin.clients.billing_type_'.($identityType === 'company' ? 'company' : 'individual')) : '-' }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.company') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->company_name ?: '-' }}</span><x-copy-value :value="$client->company_name" /></div></td></tr>
                    @if($identityType === 'company')
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.billing_tax_office') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->tax_office ?: '-' }}</span><x-copy-value :value="$client->tax_office" /></div></td></tr>
                    @endif
                    <tr><td style="padding:5px 0;color:#777;">{{ __('common.form.tax_id') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->tax_id ?: '-' }}</span><x-copy-value :value="$client->tax_id" /></div></td></tr>
                    @if($identityType === 'individual')
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.billing_national_id') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->national_id ?: '-' }}</span><x-copy-value :value="$client->national_id" /></div></td></tr>
                    @endif
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.email') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span><a href="mailto:{{ $client->email }}" style="color:#337ab7;">{{ $client->email }}</a></span><x-copy-value :value="$client->email" /></div></td></tr>
                    {{-- A block, not @php(...): an inline @php before a later @endphp is read as
                         the start of that block and swallows the rows in between. --}}
                    @php
                        // Client::owner() reads the logins this page already loaded.
                        $ownerLogin = $client->owner();
                    @endphp
                    @if($ownerLogin)
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.email_verification') }}</td><td style="padding:5px 0;">
                        @if($ownerLogin->hasVerifiedEmail())
                        <span class="badge-active">{{ __('admin.clients.email_verified', ['date' => $ownerLogin->email_verified_at->format(date_fmt())]) }}</span>
                        @else
                        <span style="color:#a94442;">{{ __('admin.clients.email_unverified') }}</span>
                        @if(auth('admin')->user()?->hasPermission('edit_clients'))
                        <form method="POST" action="{{ route('admin.clients.verify-email', $client) }}" style="display:inline;margin-left:8px;">
                            @csrf
                            <button type="submit" class="btn btn-default btn-sm" onclick="return pnConfirm(event, @js(__('admin.clients.verify_email_confirm', ['email' => $ownerLogin->email])))">{{ __('admin.clients.verify_email') }}</button>
                        </form>
                        @endif
                        @endif
                    </td></tr>
                    @endif
                    <tr><td style="padding:5px 0;color:#777;">{{ __('common.form.billing_email') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>@if($client->billing_email)<a href="mailto:{{ $client->billing_email }}" style="color:#337ab7;">{{ $client->billing_email }}</a>@else - @endif</span><x-copy-value :value="$client->billing_email" /></div></td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.phone') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->full_phone ?: '-' }}</span><x-copy-value :value="$client->full_phone" /></div></td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.address') }}</td><td style="padding:5px 0;"><div style="display:flex;align-items:center;justify-content:space-between;gap:8px;"><span>{{ $client->address1 ?: '-' }}@if($client->city)<br>{{ $client->city }}{{ $client->state ? ', '.$client->state : '' }} {{ $client->postcode }}@endif</span><x-copy-value :value="$addressCopy" /></div></td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.country') }}</td><td style="padding:5px 0;">{{ $client->country ?: '-' }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.registered') }}</td><td style="padding:5px 0;">{{ $client->created_at->format(date_fmt()) }}</td></tr>
                </table>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:10px;">
                    <button type="button" class="btn btn-default btn-sm" data-billing-copy data-copy-text="{{ $copyText }}" title="{{ __('admin.clients.billing_copy') }}" aria-label="{{ __('admin.clients.billing_copy') }}"><i class="far fa-copy" aria-hidden="true"></i> {{ __('common.actions.copy') }}</button>
                    <a href="{{ route('admin.clients.edit', $client) }}" class="btn btn-default btn-sm">{{ __('admin.clients.edit_client') }}</a>
                </div>
            </div>
        </div>
        @if($customFields->isNotEmpty())
        <div class="panel" style="margin-top:10px;">
            <div class="panel-heading panel-primary">{{ __('admin.clients.custom_fields') }}</div>
            <div class="panel-body">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    @foreach($customFields as $field)
                    <tr><td style="padding:5px 0;color:#777;width:40%;">{{ $field->field_name }}</td><td style="padding:5px 0;font-weight:600;">{{ $field->values->first()?->value ?: '-' }}</td></tr>
                    @endforeach
                </table>
            </div>
        </div>
        @endif
    </div>

    {{-- Column 2 --}}
    <div>
        <div class="panel">
            <div class="panel-heading panel-primary">{{ __('admin.clients.billing_summary') }}</div>
            <div class="panel-body">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    @php
                        $paid   = isset($invoiceSummary) ? ($invoiceSummary['paid'] ?? 0) : 0;
                        $unpaid = isset($invoiceSummary) ? ($invoiceSummary['unpaid'] ?? 0) : 0;
                        $ovrd   = isset($invoiceSummary) ? ($invoiceSummary['overdue'] ?? 0) : 0;
                        $total  = isset($invoiceSummary) ? ($invoiceSummary['total'] ?? 0) : 0;
                    @endphp
                    <tr><td style="padding:5px 0;color:#777;width:50%;">{{ __('admin.clients.paid_invoices') }}</td><td style="padding:5px 0;font-weight:600;color:#5cb85c;">{{ $paid }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.unpaid_invoices') }}</td><td style="padding:5px 0;font-weight:600;color:#f0ad4e;">{{ $unpaid }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.overdue_invoices') }}</td><td style="padding:5px 0;font-weight:600;color:#d9534f;">{{ $ovrd }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.total_invoices') }}</td><td style="padding:5px 0;font-weight:600;">{{ $invoiceCount }}</td></tr>
                    <tr style="border-top:1px solid #eee;"><td style="padding:8px 0 5px;color:#777;">{{ __('admin.clients.credit_balance') }}</td><td style="padding:8px 0 5px;font-weight:600;color:#5cb85c;">{{ money_fmt($client->credit) }}</td></tr>
                </table>
            </div>
        </div>
        <div class="panel" style="margin-top:10px;">
            <div class="panel-heading panel-primary">{{ __('admin.clients.other_info') }}</div>
            <div class="panel-body">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr><td style="padding:5px 0;color:#777;width:50%;">{{ __('admin.clients.status') }}</td><td style="padding:5px 0;"><span class="badge-{{ strtolower($client->status->value) }}">{{ status_label($client->status->value) }}</span></td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.tax_exempt') }}</td><td style="padding:5px 0;">{{ $client->tax_exempt ? 'Yes' : 'No' }}</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.created') }}</td><td style="padding:5px 0;">{{ $client->created_at->format(date_fmt()) }}</td></tr>
                    @php($consent = \App\Models\MarketingConsent::where('client_id', $client->id)->first())
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.marketing_consent') }}</td><td style="padding:5px 0;">@if($consent?->email_opt_in){{ __('admin.clients.marketing_yes', ['date' => $consent->consented_at?->format(date_fmt()) ?? '-', 'source' => $consent->source]) }}@elseif($consent){{ __('admin.clients.marketing_withdrawn', ['date' => $consent->withdrawn_at?->format(date_fmt()) ?? '-']) }}@else{{ __('admin.clients.marketing_no') }}@endif</td></tr>
                    <tr><td style="padding:5px 0;color:#777;">{{ __('admin.clients.last_login') }}</td><td style="padding:5px 0;">{{ $client->users->max('last_login')?->diffForHumans() ?? __('admin.clients.never') }}</td></tr>
                </table>
            </div>
        </div>
    </div>

    {{-- Column 3 --}}
    <div>
        <div class="panel">
            <div class="panel-heading panel-primary">{{ __('admin.clients.quick_actions') }}</div>
            <div class="panel-body" style="display:flex;flex-direction:column;gap:6px;">
                @if(session('invite_link'))
                <div style="border:1px solid #5cb85c;border-radius:4px;padding:8px;font-size:12px;">
                    <strong>{{ __('admin.clients.invite_link_ready', ['email' => session('invite_link')['email']]) }}</strong>
                    <input type="text" readonly value="{{ session('invite_link')['link'] }}" class="form-control" style="margin:6px 0;font-size:12px;" onclick="this.select()">
                    <button type="button" class="btn btn-default btn-sm" onclick="navigator.clipboard.writeText(this.previousElementSibling.value); this.textContent=@js(__('admin.clients.invite_link_copied'))">{{ __('admin.clients.invite_link_copy') }}</button>
                    <div style="color:#777;margin-top:4px;">{{ __('admin.clients.invite_link_hint', ['days' => \App\Models\UserInvite::VALID_DAYS]) }}</div>
                </div>
                @endif
                @if(auth('admin')->user()?->hasPermission('edit_clients'))
                <form method="POST" action="{{ route('admin.clients.invite-link', $client) }}" style="display:flex;gap:6px;">
                    @csrf
                    <input type="email" name="email" value="{{ $client->email }}" class="form-control" style="font-size:12px;" required aria-label="{{ __('admin.clients.email') }}">
                    <button type="submit" class="btn btn-default btn-sm" style="white-space:nowrap;" title="{{ __('admin.clients.invite_link_title') }}">{{ __('admin.clients.invite_link') }}</button>
                </form>
                @endif
                <a href="{{ route('admin.clients.show', ['client' => $client, 'tab' => 'notes']) }}" class="btn btn-default btn-sm" style="width:100%;text-align:left;">{{ __('admin.clients.add_note_link') }}</a>
                <a href="{{ route('admin.tickets.create', ['client' => $client->id]) }}" class="btn btn-default btn-sm" style="width:100%;text-align:left;">{{ __('admin.clients.new_ticket_link') }}</a>
                <a href="{{ route('admin.invoices.create', ['client_id' => $client->id]) }}" class="btn btn-default btn-sm" style="width:100%;text-align:left;">{{ __('admin.clients.new_invoice_link') }}</a>
            </div>
        </div>
        <div class="panel" style="margin-top:10px;">
            <div class="panel-heading panel-primary">{{ __('admin.clients.admin_notes') }}</div>
            <div class="panel-body">
                <form method="POST" action="{{ route('admin.clients.notes.store', $client) }}">
                    @csrf
                    <div class="form-group">
                        <textarea name="note" rows="4" required placeholder="{{ __('admin.clients.type_note') }}" class="form-control" style="font-size:13px;resize:vertical;"></textarea>
                    </div>
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-top:8px;">
                        <label style="font-size:13px;display:flex;align-items:center;gap:4px;cursor:pointer;">
                            <input type="checkbox" name="sticky" value="1"> {{ __('admin.clients.sticky') }}
                        </label>
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.clients.add_note') }}</button>
                    </div>
                </form>
                @forelse(($notes ?? collect())->take(3) as $note)
                <div style="margin-top:10px;padding:8px;background:{{ $note->sticky ? '#fffbe6' : '#f9f9f9' }};border:1px solid {{ $note->sticky ? '#e6d200' : '#eee' }};border-radius:3px;font-size:12px;">
                    <p style="margin:0 0 4px;color:#333;">{{ $note->note }}</p>
                    <span style="color:#999;">{{ $note->created_at->timezone(display_tz())->format(datetime_fmt()) }}{{ $note->sticky ? ' — ' . __('admin.clients.pinned') : '' }}</span>
                </div>
                @empty
                <p style="font-size:12px;color:#999;margin-top:8px;">{{ __('admin.clients.no_notes') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</div>

@elseif($tab === 'services')

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
    <div style="font-weight:600;">{{ __('admin.clients.tab_services') }}</div>
    <button type="button" class="btn btn-primary btn-sm" onclick="var f=document.getElementById('add-service-form');f.style.display=f.style.display==='none'?'block':'none';">{{ __('admin.clients.add_service') }}</button>
</div>

<div class="card" id="add-service-form" style="display:none;margin-bottom:16px;">
    <div class="card-header"><strong>{{ __('admin.clients.add_service') }}</strong></div>
    <div class="card-body">
        <p class="text-muted" style="font-size:12px;margin-bottom:14px;">{{ __('admin.clients.add_service_hint') }}</p>
        @if($errors->any())
        <div class="alert alert-danger" style="font-size:13px;">{{ $errors->first() }}</div>
        @endif
        <form method="POST" action="{{ route('admin.clients.services.store', $client) }}">
            @csrf
            <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:12px;">
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.product') }} <span style="color:#d9534f;">*</span></label>
                    <select name="product_id" class="form-control" required>
                        <option value="">—</option>
                        @foreach($products as $p)
                        <option value="{{ $p->id }}" @selected(old('product_id')==$p->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.service_server') }}</label>
                    <select name="server_id" id="svc-server" class="form-control">
                        <option value="">{{ __('admin.clients.service_no_server') }}</option>
                        @foreach($servers as $s)
                        <option value="{{ $s->id }}" @selected(old('server_id')==$s->id)>{{ $s->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.domain') }}</label>
                    <input type="text" name="domain" value="{{ old('domain') }}" class="form-control" placeholder="example.com">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.billing_cycle') }} <span style="color:#d9534f;">*</span></label>
                    <select name="billing_cycle" class="form-control" required>
                        @foreach(['Monthly','Quarterly','Semi-Annually','Annually','Biennially','Triennially','One-Time'] as $c)
                        <option value="{{ $c }}" @selected(old('billing_cycle')==$c)>{{ $c }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.amount') }} <span style="color:#d9534f;">*</span></label>
                    <input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', '0.00') }}" class="form-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.next_due') }}</label>
                    <input type="date" name="next_due_date" value="{{ old('next_due_date') }}" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.status') }} <span style="color:#d9534f;">*</span></label>
                    <select name="status" class="form-control" required>
                        <option value="active" @selected(old('status','active')=='active')>{{ __('common.status.active') }}</option>
                        <option value="pending" @selected(old('status')=='pending')>{{ __('common.status.pending') }}</option>
                        <option value="suspended" @selected(old('status')=='suspended')>{{ __('common.status.suspended') }}</option>
                        <option value="cancelled" @selected(old('status')=='cancelled')>{{ __('common.status.cancelled') }}</option>
                        <option value="terminated" @selected(old('status')=='terminated')>{{ __('common.status.terminated') }}</option>
                    </select>
                </div>
            </div>
            {{-- The chosen product's order options (operating system, memory...). --}}
            <div id="svc-options" style="display:none;margin-top:12px;">
                <div style="font-weight:600;font-size:13px;margin-bottom:8px;">{{ __('client.cart.configurable_options') }}</div>
                <div id="svc-options-body" style="display:grid;grid-template-columns:repeat(2,1fr);gap:12px;"></div>
            </div>
            <script>
            (function () {
                var opts = @json($productOptions ?? []);
                var product = document.querySelector('#add-service-form select[name=product_id]');
                var box = document.getElementById('svc-options'), body = document.getElementById('svc-options-body');
                if (!product || !box) return;
                var old = @json((array) old('config_options', []));
                function esc(t) { return String(t).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
                function render() {
                    var list = opts[product.value] || [];
                    box.style.display = list.length ? '' : 'none';
                    body.innerHTML = list.map(function (o) {
                        var name = 'config_options[' + o.id + ']', prev = old[o.id];
                        var field;
                        if (o.type === 'choice') {
                            field = '<select name="' + name + '" class="form-control">' + o.subs.map(function (s) {
                                return '<option value="' + s.id + '"' + (String(prev) === String(s.id) ? ' selected' : '') + '>' + esc(s.label) + '</option>';
                            }).join('') + '</select>';
                        } else if (o.type === 'checkbox') {
                            field = '<label style="font-size:13px;display:flex;gap:6px;align-items:center;"><input type="checkbox" name="' + name + '" value="1"' + (prev ? ' checked' : '') + '> ' + esc(o.subs[0].label) + '</label>';
                        } else {
                            field = '<input type="number" name="' + name + '" class="form-control" min="' + o.min + '"' + (o.max ? ' max="' + o.max + '"' : '') + ' value="' + esc(prev !== undefined ? prev : o.min) + '">';
                        }
                        return '<div class="form-group" style="margin:0;"><label class="form-label">' + esc(o.name) + '</label>' + field + '</div>';
                    }).join('');
                }
                product.addEventListener('change', render);
                render();
            })();
            </script>
            <div class="form-group" id="link-account-row" style="margin-top:12px;display:none;">
                <label class="form-label">{{ __('admin.clients.link_existing') }}</label>
                <select name="link_user_id" id="link-user-id" class="form-control">
                    <option value="">{{ __('admin.clients.link_none') }}</option>
                </select>
                <div class="text-muted" style="font-size:12px;margin-top:4px;">{{ __('admin.clients.link_existing_hint') }}</div>
            </div>
            <label style="display:flex;align-items:flex-start;gap:8px;margin-top:12px;font-size:13px;cursor:pointer;">
                <input type="checkbox" name="provision" value="1" id="svc-provision" {{ old('provision') ? 'checked' : '' }} style="margin-top:3px;">
                <span><strong>{{ __('admin.clients.provision_now') }}</strong><br><span class="text-muted" style="font-size:12px;">{{ __('admin.clients.provision_now_hint') }}</span></span>
            </label>
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:12px;">{{ __('admin.clients.add_service') }}</button>
        </form>
        <script>
        (function () {
            var srv = document.getElementById('svc-server'),
                link = document.getElementById('link-user-id'),
                row = document.getElementById('link-account-row'),
                prov = document.getElementById('svc-provision');
            if (!srv || !link || !row) return;
            var base = "{{ url('admin/servers') }}";
            function toggleRow() { row.style.display = (prov && prov.checked) ? 'none' : (srv.value ? 'block' : 'none'); }
            function loadAccounts() {
                link.innerHTML = '<option value="">{{ __('admin.clients.link_none') }}</option>';
                if (!srv.value) { toggleRow(); return; }
                fetch(base + '/' + srv.value + '/accounts', {headers: {'X-Requested-With': 'XMLHttpRequest'}})
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        (d.accounts || []).forEach(function (a) {
                            var o = document.createElement('option');
                            o.value = a.id;
                            o.textContent = a.username + (a.email ? ' (' + a.email + ')' : '') + (a.kind === 'reseller' ? ' — ' + @json(__('admin.clients.link_reseller')) : '') + (a.status && a.status !== 'active' ? ' — ' + a.status : '');
                            link.appendChild(o);
                        });
                    })
                    .catch(function () {});
                toggleRow();
            }
            srv.addEventListener('change', loadAccounts);
            if (prov) prov.addEventListener('change', toggleRow);
            if (srv.value) loadAccounts();
        })();
        </script>
    </div>
</div>

<div class="card">
    @if($services->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.services.no_services') }}</div>
    @else
    @if($canInvoiceItems)
    <form method="GET" action="{{ route('admin.invoices.create') }}" id="invoice-services-form">
        <input type="hidden" name="client_id" value="{{ $client->id }}">
    </form>
    @endif
    <table class="data-table">
        <thead><tr>
            @if($canInvoiceItems)<th style="width:30px;"></th>@endif
            <th>{{ __('common.table.product') }}</th><th>{{ __('common.table.domain') }}</th><th>{{ __('common.table.billing_cycle') }}</th><th>{{ __('common.table.amount') }}</th><th>{{ __('admin.clients.next_due') }}</th><th>{{ __('common.table.status') }}</th>
        </tr></thead>
        <tbody>
        @foreach($services as $service)
        <tr>
            @if($canInvoiceItems)<td><input type="checkbox" name="services[]" value="{{ $service->id }}" form="invoice-services-form"></td>@endif
            <td><a href="{{ route('admin.services.show', $service) }}" style="color:#337ab7;">{{ $service->product?->name ?? 'N/A' }}</a></td>
            <td>{{ $service->domain ?? '-' }}</td>
            <td>{{ cycle_label($service->billing_cycle) }}</td>
            <td>{{ money_fmt($service->amount) }}@if($service->recurringTotalWithAddons() > (float) $service->amount + 0.009)<span style="color:#999;"> ({{ __('admin.services.total_with_addons') }}: {{ money_fmt($service->recurringTotalWithAddons()) }})</span>@endif</td>
            <td>{{ $service->next_due_date?->format(date_fmt()) ?? '-' }}</td>
            <td><span class="badge-{{ strtolower($service->status) }}">{{ status_label($service->status) }}</span></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @if($canInvoiceItems)
    <div style="padding:10px 15px 0;"><button type="submit" form="invoice-services-form" class="btn btn-default btn-sm">{{ __('admin.invoices.invoice_selected_items') }}</button></div>
    @endif
    <div style="padding:10px 15px;">{{ $services->appends(['tab' => 'services'])->links() }}</div>
    @endif
</div>

@elseif($tab === 'domains')

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
    <div style="font-weight:600;">{{ __('admin.clients.tab_domains') }}</div>
    <button type="button" class="btn btn-primary btn-sm" onclick="var f=document.getElementById('add-domain-form');f.style.display=f.style.display==='none'?'block':'none';">{{ __('admin.clients.add_domain') }}</button>
</div>

<div class="card" id="add-domain-form" style="display:{{ $errors->any() ? 'block' : 'none' }};margin-bottom:16px;">
    <div class="card-header"><strong>{{ __('admin.clients.add_domain') }}</strong></div>
    <div class="card-body">
        <p class="text-muted" style="font-size:12px;margin-bottom:14px;">{{ __('admin.clients.add_domain_hint') }}</p>
        @if($errors->any())
        <div class="alert alert-danger" style="font-size:13px;">{{ $errors->first() }}</div>
        @endif
        <form method="POST" action="{{ route('admin.clients.domains.store', $client) }}">
            @csrf
            <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:12px;">
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.domain') }} <span style="color:#d9534f;">*</span></label>
                    <input type="text" name="domain" value="{{ old('domain') }}" class="form-control" placeholder="example.com" required>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.domain_registrar') }}</label>
                    <select name="registrar" class="form-control">
                        <option value="">{{ __('admin.clients.domain_registrar_placeholder') }}</option>
                        @foreach($registrars as $key => $label)
                        <option value="{{ $key }}" @selected(old('registrar') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.registered') }}</label>
                    <input type="date" name="registration_date" value="{{ old('registration_date') }}" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.domains.expiry_date') }}</label>
                    <input type="date" name="expiry_date" value="{{ old('expiry_date') }}" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.next_due') }}</label>
                    <input type="date" name="next_due_date" value="{{ old('next_due_date') }}" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.domain_recurring') }} <span style="color:#d9534f;">*</span></label>
                    <input type="number" step="0.01" min="0" name="recurring_amount" value="{{ old('recurring_amount', '0.00') }}" class="form-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.clients.domain_first_payment') }}</label>
                    <input type="number" step="0.01" min="0" name="first_payment_amount" value="{{ old('first_payment_amount') }}" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('common.table.status') }} <span style="color:#d9534f;">*</span></label>
                    <select name="status" class="form-control" required>
                        <option value="active" @selected(old('status','active')=='active')>{{ __('common.status.active') }}</option>
                        <option value="grace" @selected(old('status')=='grace')>{{ __('admin.domain_pricing.grace') }}</option>
                        <option value="pending" @selected(old('status')=='pending')>{{ __('common.status.pending') }}</option>
                        <option value="expired" @selected(old('status')=='expired')>{{ __('common.status.expired') }}</option>
                        <option value="cancelled" @selected(old('status')=='cancelled')>{{ __('common.status.cancelled') }}</option>
                    </select>
                </div>
            </div>
            <p class="text-muted" style="font-size:12px;margin-top:10px;">{{ __('admin.clients.add_domain_renewal_note') }}</p>
            <button type="submit" class="btn btn-primary btn-sm" style="margin-top:6px;">{{ __('admin.clients.add_domain') }}</button>
        </form>
    </div>
</div>

<div class="card">
    @if($domains->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.domains.no_domains') }}</div>
    @else
    @if($canInvoiceItems)
    <form method="GET" action="{{ route('admin.invoices.create') }}" id="invoice-domains-form">
        <input type="hidden" name="client_id" value="{{ $client->id }}">
    </form>
    @endif
    <table class="data-table">
        <thead><tr>
            @if($canInvoiceItems)<th style="width:30px;"></th>@endif
            <th>{{ __('common.table.domain') }}</th><th>{{ __('common.table.registrar') }}</th><th>{{ __('admin.clients.registered') }}</th><th>{{ __('admin.domains.expiry_date') }}</th><th>{{ __('common.table.status') }}</th><th style="text-align:right;">{{ __('common.table.actions') }}</th>
        </tr></thead>
        <tbody>
        @foreach($domains as $domain)
        <tr>
            @if($canInvoiceItems)<td><input type="checkbox" name="domains[]" value="{{ $domain->id }}" form="invoice-domains-form"></td>@endif
            <td style="font-weight:600;"><a href="{{ route('admin.domains.show', $domain) }}" style="text-decoration:none;color:inherit;">{{ $domain->domain }}</a></td>
            <td>{{ $domain->registrar ?? '-' }}</td>
            <td>{{ $domain->registration_date?->format(date_fmt()) ?? '-' }}</td>
            <td>{{ $domain->expiry_date?->format(date_fmt()) ?? '-' }}</td>
            <td><span class="badge-{{ strtolower($domain->status) }}">{{ status_label($domain->status) }}</span></td>
            <td style="text-align:right;">
                <a href="{{ route('admin.domains.show', $domain) }}" class="btn btn-default btn-xs">{{ __('common.actions.view') }}</a>
            </td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @if($canInvoiceItems)
    <div style="padding:10px 15px 0;"><button type="submit" form="invoice-domains-form" class="btn btn-default btn-sm">{{ __('admin.invoices.invoice_selected_items') }}</button></div>
    @endif
    <div style="padding:10px 15px;">{{ $domains->appends(['tab' => 'domains'])->links() }}</div>
    @endif
</div>

@elseif($tab === 'invoices')
@if(auth('admin')->user()?->role?->hasPermission('create_invoices'))
<div style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:10px;">
    <form method="POST" action="{{ route('admin.invoices.generate-due') }}" style="display:inline;" title="{{ __('admin.invoices.generate_due_hint') }}">
        @csrf
        <input type="hidden" name="client_id" value="{{ $client->id }}">
        <button type="submit" class="btn btn-default btn-sm">{{ __('admin.invoices.generate_due') }}</button>
    </form>
    <a href="{{ route('admin.invoices.create', ['client_id' => $client->id]) }}" class="btn btn-primary btn-sm">{{ __('admin.clients.add_invoice') }}</a>
</div>
@endif
<div class="card">
    @if($invoices->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.invoices.no_invoices') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('common.table.invoice_num') }}</th><th>{{ __('common.table.date') }}</th><th>{{ __('common.table.due_date') }}</th><th>{{ __('common.table.total') }}</th><th>{{ __('common.table.status') }}</th>
        </tr></thead>
        <tbody>
        @foreach($invoices as $inv)
        <tr>
            <td><a href="{{ route('admin.invoices.show', $inv) }}" style="color:#337ab7;">{{ $inv->invoice_num }}</a></td>
            <td>{{ $inv->date?->format(date_fmt()) ?? '-' }}</td>
            <td>{{ $inv->due_date?->format(date_fmt()) ?? '-' }}</td>
            <td style="font-weight:600;">{{ money_fmt($inv->total) }}</td>
            <td><span class="badge-{{ strtolower($inv->status) }}">{{ invoice_status_label($inv->status) }}</span></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    <div style="padding:10px 15px;">{{ $invoices->appends(['tab' => 'invoices'])->links() }}</div>
    @endif
</div>

@elseif($tab === 'tickets')
<div class="card">
    @if($tickets->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.tickets.no_tickets') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('common.table.id') }}</th><th>{{ __('common.table.department') }}</th><th>{{ __('common.table.subject') }}</th><th>{{ __('common.table.priority') }}</th><th>{{ __('common.table.last_reply') }}</th><th>{{ __('common.table.status') }}</th>
        </tr></thead>
        <tbody>
        @foreach($tickets as $ticket)
        <tr>
            <td style="font-family:monospace;font-size:12px;">{{ $ticket->tid }}</td>
            <td>{{ $ticket->department->name ?? '-' }}</td>
            <td><a href="{{ route('admin.tickets.show', $ticket) }}" style="color:#337ab7;">{{ $ticket->title }}</a></td>
            <td><span style="font-size:11px;">{{ ucfirst($ticket->priority) }}</span></td>
            <td style="font-size:12px;">{{ $ticket->last_reply?->diffForHumans() ?? '-' }}</td>
            <td><span class="badge-{{ strtolower($ticket->status) }}">{{ status_label($ticket->status) }}</span></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    <div style="padding:10px 15px;">{{ $tickets->appends(['tab' => 'tickets'])->links() }}</div>
    @endif
</div>

@elseif($tab === 'notes')
<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>{{ __('admin.clients.add_note') }}</strong></div>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.clients.notes.store', $client) }}">
            @csrf
            <div class="form-group">
                <textarea name="note" rows="4" required placeholder="{{ __('admin.clients.type_your_note') }}" class="form-control"></textarea>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-top:8px;">
                <label style="font-size:13px;display:flex;align-items:center;gap:4px;cursor:pointer;">
                    <input type="checkbox" name="sticky" value="1"> {{ __('admin.clients.sticky_note') }}
                </label>
                <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.clients.add_note') }}</button>
            </div>
        </form>
    </div>
</div>
@forelse($notes as $note)
<div class="card note-card"
     data-update-url="{{ route('admin.clients.notes.update', [$client, $note]) }}"
     data-delete-url="{{ route('admin.clients.notes.destroy', [$client, $note]) }}"
     data-sticky="{{ $note->sticky ? '1' : '0' }}"
     style="margin-bottom:8px;{{ $note->sticky ? 'border-left:4px solid #f0ad4e;' : '' }}">
    <div class="card-body" style="padding:10px 15px;">
        <div style="margin-bottom:6px;">
            <span style="font-size:11px;color:#6c757d;">
                {{ __('admin.clients.author') }} <span style="color:#1a4d80;font-weight:500;">{{ $note->admin }}</span> · {{ $note->created_at->timezone(display_tz())->format(datetime_fmt()) }}
                @if($note->sticky)<span style="color:#f0ad4e;"> · {{ __('admin.clients.pinned') }}</span>@endif
            </span>
            @if($note->edited_by)
            <div style="font-size:11px;color:#6c757d;margin-top:2px;">
                {{ __('admin.clients.edited_by') }} <span style="color:#1a4d80;font-weight:500;">{{ $note->edited_by }}</span> · {{ $note->updated_at->timezone(display_tz())->format(datetime_fmt()) }}
            </div>
            @endif
        </div>
        <textarea class="note-edit form-control" rows="2" style="font-size:13px;">{{ $note->note }}</textarea>
        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:6px;">
            <span class="note-status" style="font-size:11px;color:#46a546;"></span>
            <button type="button" class="note-delete btn btn-danger btn-sm">{{ __('common.actions.delete') }}</button>
        </div>
    </div>
</div>
@empty
<p style="color:#999;font-size:13px;">{{ __('admin.clients.no_notes') }}</p>
@endforelse

<script>
(function () {
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function post(url, method, data) {
        return fetch(url, {
            method: method,
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(data),
        }).then(function (r) { return r.json(); });
    }

    document.querySelectorAll('.note-card').forEach(function (card) {
        var area = card.querySelector('.note-edit');
        var del = card.querySelector('.note-delete');
        var status = card.querySelector('.note-status');
        var original = area.value;

        function flash(ok, text) {
            if (!status) return;
            status.textContent = text;
            status.style.color = ok ? '#46a546' : '#c43c35';
            clearTimeout(status._t);
            status._t = setTimeout(function () { status.textContent = ''; }, 2500);
        }

        area.addEventListener('blur', function () {
            var val = area.value.trim();
            if (val === '') {
                area.value = original;
                return;
            }
            if (val === original) return;
            post(card.getAttribute('data-update-url'), 'POST', { note: val })
                .then(function (d) {
                    if (d && d.success) {
                        area.value = d.note;
                        original = d.note;
                        flash(true, @json(__('messages.success.note_updated')));
                    } else {
                        area.value = original;
                        flash(false, @json(__('messages.error.note_update_failed')));
                    }
                })
                .catch(function () {
                    area.value = original;
                    flash(false, @json(__('messages.error.note_update_failed')));
                });
        });

        area.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                area.value = original;
                area.blur();
            }
        });

        del.addEventListener('click', function () {
            pnDialog.confirm(@js(__('admin.confirm_delete')), { danger: true }).then(function (yes) {
                if (!yes) return;
                post(card.getAttribute('data-delete-url'), 'DELETE', {})
                    .then(function (d) {
                        if (d && d.success) {
                            card.remove();
                        }
                    })
                    .catch(function () {});
            });
        });
    });
})();
</script>

@elseif($tab === 'contacts')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
    <div style="font-weight:600;">{{ __('admin.clients.tab_contacts') }}</div>
    @if($canEditContacts)
    <button type="button" class="btn btn-primary btn-sm" onclick="openModal('add-contact')">{{ __('admin.clients.add_contact') }}</button>
    @endif
</div>
@if($errors->any())
<div class="alert alert-danger" style="font-size:13px;">{{ $errors->first() }}</div>
@endif
<div class="card">
    @if($contacts->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.clients.no_contacts') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('common.table.name') }}</th><th>{{ __('common.table.email') }}</th><th>{{ __('common.form.phone') }}</th><th>{{ __('client.contacts.receives') }}</th>
            @if($canEditContacts)<th></th>@endif
        </tr></thead>
        <tbody>
        @foreach($contacts as $contact)
        <tr>
            <td style="font-weight:500;">{{ $contact->full_name }}@if($contact->company_name)<div style="font-size:12px;color:#777;font-weight:400;">{{ $contact->company_name }}</div>@endif</td>
            <td>{{ $contact->email }}</td>
            <td>{{ $contact->phone_number ?: '-' }}</td>
            <td style="font-size:12px;color:#777;">
                {{ collect($emailKinds)->filter(fn ($label, $kind) => $contact->{$kind})->implode(', ') ?: __('client.contacts.receives_nothing') }}
            </td>
            @if($canEditContacts)
            <td style="text-align:right;white-space:nowrap;">
                <button type="button" class="btn btn-default btn-xs" onclick="openModal('edit-contact-{{ $contact->id }}')">{{ __('common.actions.edit') }}</button>
                <form method="POST" action="{{ route('admin.clients.contacts.destroy', [$client, $contact]) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('client.contacts.confirm_remove')))">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-danger btn-xs">{{ __('common.actions.remove') }}</button>
                </form>
            </td>
            @endif
        </tr>
        @endforeach
        </tbody>
    </table>
    @endif
</div>

@if($canEditContacts)
{{-- Same fields as the customer's own Contacts page. The add form has no
     email boxes there either: a new contact gets every kind, and the boxes
     are on the edit form. --}}
<x-modal name="add-contact" title="{{ __('admin.clients.add_contact') }}" maxWidth="md">
    <form method="POST" action="{{ route('admin.clients.contacts.store', $client) }}">
        @csrf
        <div class="form-grid-2">
            <div class="form-group"><label class="form-label">{{ __('common.form.first_name') }} <span style="color:#d9534f;">*</span></label><input type="text" name="first_name" value="{{ old('first_name') }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.last_name') }} <span style="color:#d9534f;">*</span></label><input type="text" name="last_name" value="{{ old('last_name') }}" required class="form-control"></div>
        </div>
        <div class="form-group"><label class="form-label">{{ __('common.form.email_address') }} <span style="color:#d9534f;">*</span></label><input type="email" name="email" value="{{ old('email') }}" required class="form-control"></div>
        <div class="form-group"><label class="form-label">{{ __('common.form.company_name') }}</label><input type="text" name="company_name" value="{{ old('company_name') }}" class="form-control"></div>
        <div class="form-group"><label class="form-label">{{ __('common.form.phone_number') }}</label><input type="text" name="phone_number" value="{{ old('phone_number') }}" class="form-control"></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
            <button type="button" onclick="closeModal('add-contact')" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.clients.add_contact') }}</button>
        </div>
    </form>
</x-modal>

@foreach($contacts as $contact)
<x-modal name="edit-contact-{{ $contact->id }}" title="{{ __('admin.clients.edit_contact') }}" maxWidth="md">
    <form method="POST" action="{{ route('admin.clients.contacts.update', [$client, $contact]) }}">
        @csrf @method('PUT')
        <div class="form-grid-2">
            <div class="form-group"><label class="form-label">{{ __('common.form.first_name') }} <span style="color:#d9534f;">*</span></label><input type="text" name="first_name" value="{{ $contact->first_name }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.last_name') }} <span style="color:#d9534f;">*</span></label><input type="text" name="last_name" value="{{ $contact->last_name }}" required class="form-control"></div>
        </div>
        <div class="form-group"><label class="form-label">{{ __('common.form.email_address') }} <span style="color:#d9534f;">*</span></label><input type="email" name="email" value="{{ $contact->email }}" required class="form-control"></div>
        <div class="form-group"><label class="form-label">{{ __('common.form.company_name') }}</label><input type="text" name="company_name" value="{{ $contact->company_name }}" class="form-control"></div>
        <div class="form-group"><label class="form-label">{{ __('common.form.phone_number') }}</label><input type="text" name="phone_number" value="{{ $contact->phone_number }}" class="form-control"></div>
        <div class="form-group">
            <label class="form-label">{{ __('client.contacts.receives') }}</label>
            @foreach($emailKinds as $kind => $label)
            <label style="display:flex;align-items:center;gap:6px;font-weight:400;font-size:13px;">
                <input type="checkbox" name="{{ $kind }}" value="1" @checked($contact->{$kind})>
                {{ $label }}
            </label>
            @endforeach
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
            <button type="button" onclick="closeModal('edit-contact-{{ $contact->id }}')" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.save_changes') }}</button>
        </div>
    </form>
</x-modal>
@endforeach
@endif

@elseif($tab === 'users')
<p style="color:#777;font-size:13px;margin:0 0 12px;">{{ __('admin.clients.users_intro') }}</p>
<div class="card">
    @if($logins->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.clients.no_users') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('common.table.name') }}</th><th>{{ __('common.table.email') }}</th><th>{{ __('client.account_users.permissions') }}</th><th>{{ __('admin.clients.last_login') }}</th>
        </tr></thead>
        <tbody>
        @foreach($logins as $row)
        <tr>
            <td style="font-weight:500;">{{ trim($row['login']->first_name.' '.$row['login']->last_name) ?: '-' }}</td>
            <td>{{ $row['login']->email }}</td>
            <td style="font-size:12px;">
                @if($row['owner'])
                <strong>{{ __('client.account_users.owner') }}</strong>
                @elseif(count($row['permissions']) === $allPermissionCount)
                {{ __('admin.clients.users_all_permissions') }}
                @elseif($row['permissions'] === [])
                <span style="color:#777;">{{ __('admin.clients.users_no_permissions') }}</span>
                @else
                {{ collect($row['permissions'])->map(fn ($perm) => __('client.account_users.perm_'.$perm))->implode(', ') }}
                @endif
            </td>
            <td style="font-size:12px;">{{ $row['login']->last_login?->diffForHumans() ?? __('admin.clients.never') }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @endif
</div>

@elseif($tab === 'log')
<div class="card">
    @if($logs->isEmpty())
    <div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.clients.no_activity') }}</div>
    @else
    <table class="data-table">
        <thead><tr>
            <th>{{ __('common.table.date') }}</th><th>{{ __('admin.clients.admin') }}</th><th>{{ __('admin.clients.action') }}</th><th>{{ __('common.table.description') }}</th>
        </tr></thead>
        <tbody>
        @foreach($logs as $log)
        <tr>
            <td style="font-size:12px;white-space:nowrap;">{{ $log->created_at->timezone(display_tz())->format(datetime_fmt()) }}</td>
            <td>{{ $log->admin ?? '-' }}</td>
            <td>{{ $log->action ?? '-' }}</td>
            <td>{{ $log->description }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
    <div style="padding:10px 15px;">{{ $logs->appends(['tab' => 'log'])->links() }}</div>
    @endif
</div>
@endif

@push('scripts')
<script>
(function () {
    // ok=false is a copy that did not happen: the browser refused the
    // clipboard and execCommand answered false. Saying "Copied" then would be
    // a lie the operator only finds out about when they paste.
    function done(button, ok) {
        var icon = ok ? 'fa-check' : 'fa-times';
        var label = ok ? @json(__('admin.clients.billing_copied')) : @json(__('common.actions.copy_failed'));

        if (button.hasAttribute('data-billing-copy')) {
            var was = button.innerHTML;
            button.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i> ' + label;
            setTimeout(function () { button.innerHTML = was; }, 1500);
            return;
        }

        var wasIcon = button.innerHTML;
        var wasTitle = button.getAttribute('title');
        button.innerHTML = '<i class="fas ' + icon + '"></i>';
        if (! ok) { button.setAttribute('title', label); }
        setTimeout(function () {
            button.innerHTML = wasIcon;
            if (wasTitle !== null) { button.setAttribute('title', wasTitle); }
        }, 1500);
    }

    function copy(text, button) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(function () { done(button, true); }, function () { fallback(text, button); });
            return;
        }

        fallback(text, button);
    }

    function fallback(text, button) {
        // A temporary textarea works without the Clipboard API and without
        // leaving anything selectable on the page.
        var area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        var ok = false;
        // execCommand answers false when it is refused and throws where it has
        // been removed; both mean nothing reached the clipboard.
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        area.remove();
        done(button, ok);
    }

    document.querySelectorAll('[data-copy-value], [data-billing-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            var text = button.hasAttribute('data-copy-value')
                ? button.getAttribute('data-copy-value')
                : (button.getAttribute('data-copy-text') || '');
            copy(text, button);
        });
    });
})();
</script>
@endpush
@endsection
