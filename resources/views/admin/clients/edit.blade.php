@extends('admin.layouts.app')
@section('title', __('admin.clients.edit_client') . ': ' . $client->full_name)
@section('content')
<div class="page-header">
    <h1>{{ __('admin.clients.edit_client') }}: {{ $client->full_name }}</h1>
    <a href="{{ route('admin.clients.show', $client) }}" class="btn btn-default btn-sm">&larr; {{ __('common.actions.back') }}</a>
</div>
@if($errors->any())
<div style="padding:10px 15px;background:#f2dede;border:1px solid #ebccd1;border-radius:4px;color:#a94442;margin-bottom:15px;font-size:13px;">
    @foreach($errors->all() as $e)<div>&bull; {{ $e }}</div>@endforeach
</div>
@endif
<div class="card">
    <div class="card-body">
        <form method="POST" action="{{ route('admin.clients.update', $client) }}">
            @csrf @method('PUT')
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 15px;">
                <div class="form-group"><label class="form-label">{{ __('common.form.first_name') }}<span style="color:#d9534f;">*</span></label><input type="text" name="first_name" value="{{ old('first_name', $client->first_name) }}" required class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.last_name') }}<span style="color:#d9534f;">*</span></label><input type="text" name="last_name" value="{{ old('last_name', $client->last_name) }}" required class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.email') }}<span style="color:#d9534f;">*</span></label><input type="email" name="email" value="{{ old('email', $client->email) }}" required class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.billing_email') }}</label><input type="email" name="billing_email" value="{{ old('billing_email', $client->billing_email) }}" class="form-control"><div style="color:var(--muted);font-size:12px;margin-top:4px;">{{ __('admin.clients.billing_email_hint') }}</div></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.company') }}</label><input type="text" name="company_name" value="{{ old('company_name', $client->company_name) }}" class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.tax_id') }}</label>
                    <div style="display:flex;gap:6px;">
                        <input type="text" name="tax_id" value="{{ old('tax_id', $client->tax_id) }}" maxlength="20" class="form-control" style="flex:1;min-width:0;">
                        <x-company-lookup />
                    </div>
                </div>
                {{-- The billing identity. Not enforced here: an admin must be able
                     to open a record with gaps, but should see them now rather
                     than when the invoice is written. Which fields matter
                     depends on the customer type. --}}
                <div class="form-group"><label class="form-label">{{ __('admin.clients.billing_type') }}</label>
                    @php $clientType = old('client_type', $client->client_type) ?: 'individual'; @endphp
                    <div style="display:flex;gap:16px;align-items:center;padding-top:6px;">
                        <label style="display:flex;align-items:center;gap:6px;font-weight:400;cursor:pointer;">
                            <input type="radio" name="client_type" value="individual" {{ $clientType === 'individual' ? 'checked' : '' }}> {{ __('admin.clients.billing_type_individual') }}
                        </label>
                        <label style="display:flex;align-items:center;gap:6px;font-weight:400;cursor:pointer;">
                            <input type="radio" name="client_type" value="company" {{ $clientType === 'company' ? 'checked' : '' }}> {{ __('admin.clients.billing_type_company') }}
                        </label>
                    </div>
                </div>
                <div class="form-group" id="tax-office-row" style="{{ strtoupper((string) old('country', $client->country)) === 'TR' ? '' : 'display:none;' }}">
                    <label class="form-label">{{ __('admin.clients.billing_tax_office') }}</label>
                    <input type="text" name="tax_office" value="{{ old('tax_office', $client->tax_office) }}" maxlength="100" class="form-control">
                </div>
                <div class="form-group"><label class="form-label">{{ __('admin.clients.billing_national_id') }}</label><input type="text" name="national_id" value="{{ old('national_id', $client->national_id) }}" maxlength="20" class="form-control"></div>
                <div class="form-group" style="grid-column:span 2;"><label class="form-label">{{ __('common.form.address') }}</label><input type="text" name="address1" value="{{ old('address1', $client->address1) }}" class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.city') }}</label><input type="text" name="city" value="{{ old('city', $client->city) }}" class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.state') }}</label>
                    <select id="state-select" class="form-control" style="display:none !important;">
                        <option value="">{{ __('common.none') }}</option>
                        @foreach(\App\Support\Countries::PL_STATES as $voivodeship)
                        <option value="{{ $voivodeship }}" {{ old('state', $client->state) === $voivodeship ? 'selected' : '' }}>{{ $voivodeship }}</option>
                        @endforeach
                    </select>
                    <input type="text" name="state" id="state-input" value="{{ old('state', $client->state) }}" class="form-control">
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.postcode') }}</label><input type="text" name="postcode" value="{{ old('postcode', $client->postcode) }}" class="form-control"></div>
                <div class="form-group"><label class="form-label">{{ __('common.form.country') }}</label>
                    <select name="country" id="country" class="form-control">
                        @foreach(\App\Support\Countries::all() as $code => $name)
                        <option value="{{ $code }}" {{ old('country', $client->country) == $code ? 'selected' : '' }}>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.phone') }}</label>
                    <div style="display:flex;gap:6px;">
                        <select name="phone_prefix" id="phone_prefix" class="form-control" style="width:110px !important;flex-shrink:0;">
                            @foreach(\App\Support\Countries::PHONE_PREFIXES as $code => $prefix)
                            <option value="{{ $prefix }}" {{ old('phone_prefix', $client->phone_prefix ?? \App\Support\Countries::phonePrefix($client->country)) == $prefix ? 'selected' : '' }}>{{ $code }} {{ $prefix }}</option>
                            @endforeach
                        </select>
                        <input type="text" name="phone_number" value="{{ old('phone_number', $client->phone_number) }}" class="form-control" style="flex:1;min-width:0;">
                    </div>
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.status') }}</label>
                    <select name="status" class="form-control">
                        <option value="active" {{ $client->status->value == 'active' ? 'selected' : '' }}>{{ __('common.status.active') }}</option>
                        <option value="inactive" {{ $client->status->value == 'inactive' ? 'selected' : '' }}>{{ __('common.status.inactive') }}</option>
                        <option value="closed" {{ $client->status->value == 'closed' ? 'selected' : '' }}>{{ __('common.status.closed') }}</option>
                    </select>
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.language') }}</label>
                    <select name="language" class="form-control">
                        @foreach($languages ?? [] as $lang)
                        <option value="{{ $lang->code }}" @selected(old('language', $client->language) === $lang->code)>{{ $lang->native_name ?? $lang->name }} ({{ $lang->code }})</option>
                        @endforeach
                    </select>
                </div>
                {{-- Set when the client was created and, until now, nowhere after. --}}
                <div class="form-group"><label class="form-label">{{ __('common.form.group') }}</label>
                    <select name="group_id" class="form-control"><option value="">{{ __('common.none') }}</option>@foreach($groups as $g)<option value="{{ $g->id }}" @selected((string) old('group_id', $client->group_id) === (string) $g->id)>{{ $g->name }}</option>@endforeach</select>
                </div>
                @php $clientCurrencyId = (int) old('currency_id', $client->currency_id ?: $currencies->firstWhere('is_default', true)?->id); @endphp
                <div class="form-group"><label class="form-label">{{ __('common.form.currency') }}</label>
                    <select name="currency_id" class="form-control">
                        @foreach($currencies as $c)
                        <option value="{{ $c->id }}" @selected($clientCurrencyId === (int) $c->id)>{{ $c->code }}@if($c->prefix || $c->suffix) ({{ trim($c->prefix.' '.$c->suffix) }})@endif</option>
                        @endforeach
                    </select>
                    <div style="font-size:12px;color:#777;margin-top:4px;">{{ \App\Support\CustomerCurrency::enabled() ? __('admin.currencies.client_currency_hint_on') : __('admin.currencies.client_currency_hint_off') }}</div>
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.default_payment_method') }}<span style="color:#d9534f;">*</span></label>
                    <select name="default_payment_method" class="form-control">
                        @foreach($paymentMethods as $pm)
                        <option value="{{ $pm }}" {{ old('default_payment_method', $client->default_payment_method) == $pm ? 'selected' : '' }}>{{ \payment_method_label($pm) }}</option>
                        @endforeach
                    </select>
                </div>
                {{-- The customer's own payment terms; empty = Setup → General Settings. --}}
                @php $termsEom = old('payment_terms_end_of_month', $client->payment_terms_end_of_month === null ? '' : (int) $client->payment_terms_end_of_month); @endphp
                <div class="form-group"><label class="form-label">{{ __('admin.clients.payment_terms_days') }}</label>
                    <input type="number" name="payment_terms_days" min="0" max="365" class="form-control" value="{{ old('payment_terms_days', $client->payment_terms_days) }}" placeholder="{{ (int) \App\Models\Setting::get('InvoiceDueDays', 14) }}">
                    <div style="font-size:12px;color:#777;margin-top:4px;">{{ __('admin.clients.payment_terms_hint') }}</div>
                </div>
                <div class="form-group"><label class="form-label">{{ __('admin.clients.payment_terms_end_of_month') }}</label>
                    <select name="payment_terms_end_of_month" class="form-control">
                        <option value="" @selected((string) $termsEom === '')>{{ __('admin.clients.payment_terms_general', ['value' => (int) \App\Models\Setting::get('InvoiceDueEndOfMonth', 0) ? __('common.yes') : __('common.no')]) }}</option>
                        <option value="1" @selected((string) $termsEom === '1')>{{ __('common.yes') }}</option>
                        <option value="0" @selected((string) $termsEom === '0')>{{ __('common.no') }}</option>
                    </select>
                </div>
            </div>
            {{-- Billing reads both (no tax on the invoice; auto-suspend leaves the
                 account alone); the client page showed the first, nothing set either. --}}
            <div style="display:flex;flex-direction:column;gap:6px;margin-top:4px;">
                <label style="font-size:13px;display:flex;align-items:center;gap:6px;cursor:pointer;">
                    <input type="hidden" name="tax_exempt" value="0"><input type="checkbox" name="tax_exempt" value="1" @checked(old('tax_exempt', $client->tax_exempt))>
                    {{ __('admin.clients.tax_exempt') }}
                </label>
                <label style="font-size:13px;display:flex;align-items:center;gap:6px;cursor:pointer;">
                    <input type="hidden" name="override_auto_suspend" value="0"><input type="checkbox" name="override_auto_suspend" value="1" @checked(old('override_auto_suspend', $client->override_auto_suspend))>
                    {{ __('admin.clients.never_auto_suspend') }}
                </label>
            </div>
            <hr style="margin:18px 0;border:none;border-top:1px solid #e5e5e5;">
            <h4 style="margin:0 0 12px;font-size:14px;font-weight:600;">{{ __('common.form.password') }}</h4>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 15px;">
                <div class="form-group">
                    <label class="form-label">{{ __('common.form.new_password') }}<small style="color:#999;font-weight:400;"> ({{ __('admin.clients.password_optional_edit') }})</small></label>
                    <div style="display:flex;gap:6px;">
                        <input type="password" name="password" id="pw-input" class="form-control" autocomplete="new-password" oninput="checkStrength(this.value)">
                        <button type="button" onclick="generatePassword()" class="btn btn-default" style="white-space:nowrap;flex-shrink:0;" title="{{ __('admin.clients.generate_password') }}">&#x1F512; {{ __('admin.clients.generate_password') }}</button>
                        <button type="button" onclick="copyPw('pw-input', this)" class="btn btn-default" style="flex-shrink:0;" title="{{ __('common.actions.copy') }}">&#128203;</button>
                        <button type="button" onclick="togglePw('pw-input')" class="btn btn-default" style="flex-shrink:0;" title="{{ __('common.actions.toggle') }}">&#128065;</button>
                    </div>
                </div>
                <div class="form-group"><label class="form-label">{{ __('common.form.password_confirm') }}</label><input type="password" name="password_confirmation" id="pw-confirm" class="form-control" autocomplete="new-password"></div>
                <div class="form-group" style="grid-column:span 2;">
                    <div style="height:5px;border-radius:999px;background:#e5e5e5;overflow:hidden;margin-top:2px;"><div id="pwBar" style="height:100%;border-radius:999px;transition:width 0.3s,background 0.3s;width:0;background:#ef4444;"></div></div>
                    <div id="pwHint" style="font-size:12px;color:#999;margin-top:4px;"></div>
                </div>
            </div>
            @if($customFields->isNotEmpty())
            <hr style="margin:18px 0;border:none;border-top:1px solid #e5e5e5;">
            <h4 style="margin:0 0 12px;font-size:14px;font-weight:600;">{{ __('admin.clients.custom_fields') }}</h4>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 15px;">
                @foreach($customFields as $field)
                @php($value = old("custom_fields.{$field->id}", $field->values->first()?->value))
                <div class="form-group" @if($field->field_type === 'textarea') style="grid-column:span 2;" @endif>
                    <label class="form-label">{{ $field->field_name }}@if($field->required)<span style="color:#d9534f;">*</span>@endif</label>
                    @if($field->field_type === 'textarea')
                        <textarea name="custom_fields[{{ $field->id }}]" rows="3" class="form-control" @if($field->required) required @endif>{{ $value }}</textarea>
                    @elseif($field->field_type === 'select')
                        <select name="custom_fields[{{ $field->id }}]" class="form-control" @if($field->required) required @endif>
                            <option value="">{{ __('common.none') }}</option>
                            @foreach($field->options() as $opt)
                            <option value="{{ $opt }}" @if($value === $opt) selected @endif>{{ $opt }}</option>
                            @endforeach
                        </select>
                    @elseif($field->field_type === 'checkbox')
                        <div style="padding-top:6px;">
                            <label style="display:flex;align-items:center;gap:6px;font-weight:400;">
                                <input type="checkbox" name="custom_fields[{{ $field->id }}]" value="1" @if($value) checked @endif> {{ __('admin.custom_fields.checkbox_yes') }}
                            </label>
                        </div>
                    @elseif($field->field_type === 'number')
                        <input type="number" name="custom_fields[{{ $field->id }}]" value="{{ $value }}" class="form-control" @if($field->required) required @endif>
                    @elseif($field->field_type === 'date')
                        <input type="date" name="custom_fields[{{ $field->id }}]" value="{{ $value }}" class="form-control" @if($field->required) required @endif>
                    @else
                        <input type="text" name="custom_fields[{{ $field->id }}]" value="{{ $value }}" class="form-control" @if($field->regex) pattern="{{ $field->regex }}" @endif @if($field->required) required @endif>
                    @endif
                </div>
                @endforeach
            </div>
            @endif
            <div style="margin-top:10px;display:flex;gap:8px;">
                <button type="submit" class="btn btn-primary">{{ __('admin.clients.update_client') }}</button>
                <a href="{{ route('admin.clients.show', $client) }}" class="btn btn-default">{{ __('common.actions.cancel') }}</a>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var map = {!! json_encode(\App\Support\Countries::PHONE_PREFIXES) !!};
    var country = document.getElementById('country');
    var prefix = document.getElementById('phone_prefix');
    var taxOffice = document.getElementById('tax-office-row');
    var stateSelect = document.getElementById('state-select');
    var stateInput = document.getElementById('state-input');

    function syncState() {
        if (!stateSelect || !stateInput) return;
        var code = (country.value || '').toUpperCase();
        if (code === 'PL') {
            var found = false;
            for (var i = 0; i < stateSelect.options.length; i++) {
                if (stateSelect.options[i].value === stateInput.value) { stateSelect.value = stateInput.value; found = true; break; }
            }
            if (!found) stateSelect.value = '';
            stateSelect.style.setProperty('display', 'block', 'important');
            stateInput.style.setProperty('display', 'none', 'important');
        } else {
            stateSelect.style.setProperty('display', 'none', 'important');
            stateInput.style.setProperty('display', 'block', 'important');
        }
    }

    function sync() {
        var code = (country.value || '').toUpperCase();
        if (map[code] && prefix) prefix.value = map[code];
        if (taxOffice) taxOffice.style.display = (code === 'TR') ? '' : 'none';
        syncState();
    }
    if (stateSelect) stateSelect.addEventListener('change', function () { stateInput.value = stateSelect.value; });
    if (country) country.addEventListener('change', sync);
    sync();
})();
</script>
<script>
function generatePassword() {
    var upper = "ABCDEFGHJKLMNPQRSTUVWXYZ";
    var lower = "abcdefghijkmnopqrstuvwxyz";
    var digits = "23456789";
    var symbols = "!@#$%^&*_-+=?";
    var all = upper + lower + digits + symbols;
    var out = [];
    out.push(upper[Math.floor(Math.random() * upper.length)]);
    out.push(lower[Math.floor(Math.random() * lower.length)]);
    out.push(digits[Math.floor(Math.random() * digits.length)]);
    out.push(symbols[Math.floor(Math.random() * symbols.length)]);
    for (var i = 0; i < 12; i++) {
        out.push(all[Math.floor(Math.random() * all.length)]);
    }
    out.sort(function () { return Math.random() - 0.5; });
    var pw = out.join("");
    var input = document.getElementById("pw-input"), confirmInput = document.getElementById("pw-confirm");
    if (input) { input.type = "text"; input.value = pw; input.focus(); }
    if (confirmInput) { confirmInput.type = "text"; confirmInput.value = pw; }
    checkStrength(pw);
}
function togglePw(id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.type = el.type === "password" ? "text" : "password";
}
function copyPw(id, btn) {
    var el = document.getElementById(id);
    if (!el) return;
    var prev = el.type;
    el.type = "text";
    el.select();
    try { document.execCommand("copy"); } catch (e) {}
    el.type = prev;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(el.value).catch(function () {});
    }
    if (btn) {
        var orig = btn.innerHTML;
        btn.innerHTML = "&#10003;";
        setTimeout(function () { btn.innerHTML = orig; }, 1200);
    }
}
function checkStrength(v) {
    var bar = document.getElementById("pwBar"), hint = document.getElementById("pwHint");
    if (!bar || !hint) return;
    var score = 0;
    if (v.length >= 8) score++;
    if (v.length >= 12) score++;
    if (/[A-Z]/.test(v)) score++;
    if (/[0-9]/.test(v)) score++;
    if (/[^A-Za-z0-9]/.test(v)) score++;
    var levels = [
        {w:"0%",c:"#ef4444",t:"{{ __('client.password.too_short') }}"},
        {w:"20%",c:"#ef4444",t:"{{ __('client.password.very_weak') }}"},
        {w:"40%",c:"#f59e0b",t:"{{ __('client.password.weak') }}"},
        {w:"60%",c:"#f59e0b",t:"{{ __('client.password.fair') }}"},
        {w:"80%",c:"#06d6a0",t:"{{ __('client.password.strong') }}"},
        {w:"100%",c:"#10b981",t:"{{ __('client.password.very_strong') }}"}
    ];
    var l = levels[Math.min(score, 5)];
    bar.style.width = l.w; bar.style.background = l.c;
    hint.textContent = l.t; hint.style.color = l.c;
}
</script>
@endsection
