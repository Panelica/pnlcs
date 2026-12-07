@extends('client.layouts.app')
@section('title', __('client.services.upgrade_downgrade_title'))
@section('content')

<div class="page-header">
    <h1>{{ __('client.services.upgrade_downgrade') }}</h1>
    <a href="{{ route('client.services.show', $service) }}" class="btn btn-outline btn-sm">&larr; {{ __('client.services.back_to_service') }}</a>
</div>

@if(!isset($upgrades) || $upgrades->isEmpty())
<div class="pn-card">
    <div class="pn-card-body" style="text-align:center; padding:40px; color:var(--muted);">
        <p style="margin:0 0 16px;">{{ __('client.services.no_upgrades') }}</p>
        <a href="{{ route('client.services.show', $service) }}" class="btn btn-outline btn-sm">&larr; {{ __('client.services.back_to_service') }}</a>
    </div>
</div>
@else
<div style="background:#d9edf7; border:1px solid #bce8f1; color:#31708f; padding:12px 16px; border-radius:4px; font-size:13px; margin-bottom:20px;">
    {{ __('client.services.currently_on') }}: <strong>{{ $service->product?->name ?? 'Service' }}</strong> &mdash; {{ display_money_fmt($service->amount) }}/{{ cycle_label($service->billing_cycle) }}
</div>

<div class="pn-card">
    <div class="pn-card-header">{{ __('client.services.select_new_plan') }}</div>
    <div class="pn-card-body">
        <form method="POST" action="{{ route('client.services.upgrade.process', $service) }}">
            @csrf
            @if($errors->any())
            <div style="background:#f2dede;border:1px solid #ebccd1;color:#a94442;padding:10px 14px;border-radius:4px;font-size:13px;margin-bottom:16px;">
                <ul style="margin:0; padding-left:18px;">
                    @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
                </ul>
            </div>
            @endif
            <div style="display:flex; flex-direction:column; gap:10px; margin-bottom:20px;">
                @foreach($upgrades as $product)
                @php
                    // The price for the term this customer is on, worked out
                    // where the customer is known rather than guessed at here.
                    $price = $upgradePrices[$product->id] ?? null;
                    $cycle = strtolower($upgradeCycle ?? '');
                    // What the account has that this package could not hold
                    // (#276): such a package is shown, with what to remove
                    // first, and cannot be chosen until it fits.
                    $fit = $packageFits[$product->id] ?? ['problems' => [], 'warnings' => []];
                    $blocked = $fit['problems'] !== [];
                @endphp
                <div class="pn-upgrade-option" style="border:1px solid var(--border); border-radius:4px;">
                <label style="display:flex; align-items:center; gap:12px; padding:14px; cursor:{{ $blocked ? 'not-allowed' : 'pointer' }};{{ $blocked ? ' opacity:.6;' : '' }}">
                    <input type="radio" name="new_product_id" value="{{ $product->id }}" required style="margin:0;" @disabled($blocked)>
                    <div style="flex:1; min-width:0;">
                        <div style="font-weight:500; font-size:13px; color:#1a4d80;">{{ $product->name }}</div>
                        @if($product->hasDescription())
                        <div style="font-size:12px; color:var(--muted); margin-top:3px;">{{ Str::limit($product->descriptionText(), 100) }}</div>
                        @endif
                    </div>
                    @if($price)
                    <div style="text-align:right; white-space:nowrap;">
                        <div style="font-weight:600; font-size:14px;">{{ display_money_fmt($price) }}</div>
                        <div style="font-size:11px; color:var(--muted);">{{ __('client.services.per_cycle', ['cycle' => $cycle]) }}</div>
                    </div>
                    @endif
                </label>
                @if(! $blocked && isset($planOptions[$product->id]))
                {{-- This package's own options, shown when it is the one picked: the service's choices carried over, to keep or change. --}}
                <div class="pn-plan-options" data-product="{{ $product->id }}" style="display:none; padding:0 14px 14px 40px;">
                    <input type="hidden" name="plan_options_shown[{{ $product->id }}]" value="1" disabled>
                    <p style="font-size:12.5px; color:var(--muted); margin:0 0 10px;">{{ __('client.services.plan_options_hint') }}</p>
                    @foreach($optionRemovalWarnings ?? [] as $warning)
                    <div class="pn-alert pn-alert-warning" role="note" style="margin:0 0 10px; font-size:12.5px;">{{ $warning }}</div>
                    @endforeach
                    @foreach($planOptions[$product->id]['groups'] as $group)
                        @foreach($group->options as $option)
                            @continue($option->subs->isEmpty())
                            @php $selected = $planOptions[$product->id]['selected'][$option->id] ?? null; @endphp
                            <div class="form-group" style="margin-bottom:10px;">
                                <label class="form-label" for="popt-{{ $option->id }}">{{ $option->displayName() }}</label>
                                @if($option->isQuantity())
                                    <input type="number" id="popt-{{ $option->id }}" name="plan_options[{{ $product->id }}][{{ $option->id }}]" class="form-control" style="max-width:160px;" disabled
                                           value="{{ $selected ?? ($option->qty_minimum ?? 0) }}" min="{{ $option->qty_minimum ?? 0 }}" @if($option->qty_maximum) max="{{ $option->qty_maximum }}" @endif>
                                    <small style="color:var(--muted);">{{ display_money_fmt($option->subs->first()?->priceFor($upgradeCycle) ?? 0) }} {{ __('client.cart.per_unit') }}</small>
                                @elseif($option->isCheckbox())
                                    <label style="display:flex; align-items:center; gap:8px; font-size:13px;">
                                        <input type="checkbox" id="popt-{{ $option->id }}" name="plan_options[{{ $product->id }}][{{ $option->id }}]" value="1" disabled @checked($selected !== null)>
                                        <span>{{ $option->subs->first()?->displayName() ?? $option->displayName() }} (+{{ display_money_fmt($option->subs->first()?->priceFor($upgradeCycle) ?? 0) }})</span>
                                    </label>
                                @else
                                    <select id="popt-{{ $option->id }}" name="plan_options[{{ $product->id }}][{{ $option->id }}]" class="form-control" style="max-width:360px;" disabled>
                                        @foreach($option->subs as $sub)
                                        <option value="{{ $sub->id }}" @selected((string) $selected === (string) $sub->id)>{{ $sub->displayName() }} · {{ display_money_fmt($sub->priceFor($upgradeCycle)) }}</option>
                                        @endforeach
                                    </select>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                </div>
                @endif
                @if($blocked)
                <div class="pn-alert pn-alert-danger" role="note" style="display:block; margin:0 14px 14px; font-size:12.5px;">
                    <div style="font-weight:600; margin-bottom:4px;">{{ __('client.services.package_fit_intro') }}</div>
                    <ul style="margin:0; padding-left:18px;">@foreach($fit['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                </div>
                @endif
                @foreach($fit['warnings'] as $warning)
                <div class="pn-alert pn-alert-warning" role="note" style="margin:0 14px 14px; font-size:12.5px;">{{ $warning }}</div>
                @endforeach
                </div>
                @endforeach
            </div>
            <div style="display:flex; gap:8px;">
                <button type="submit" class="btn btn-primary">{{ __('client.services.request_change') }}</button>
                <a href="{{ route('client.services.show', $service) }}" class="btn btn-outline">{{ __('common.actions.cancel') }}</a>
            </div>
        </form>
    </div>
</div>
@endif

@if(! empty($planOptions))
<script>
// Only the picked package's options are shown and sent.
(function () {
    var show = function () {
        var picked = document.querySelector('input[name="new_product_id"]:checked');
        document.querySelectorAll('.pn-plan-options').forEach(function (block) {
            var on = picked !== null && block.dataset.product === picked.value;
            block.style.display = on ? 'block' : 'none';
            block.querySelectorAll('input, select').forEach(function (field) { field.disabled = ! on; });
        });
    };
    document.querySelectorAll('input[name="new_product_id"]').forEach(function (radio) { radio.addEventListener('change', show); });
    show();
})();
</script>
@endif

@if(($optionGroups ?? collect())->flatMap->options->filter(fn ($o) => $o->subs->isNotEmpty())->isNotEmpty())
{{-- Raise the options on this same package: more RAM, a bigger disk. Charged for the days left in the cycle. --}}
<div class="pn-card" style="margin-top:16px;">
    <div class="pn-card-header">{{ __('client.services.options_title') }}</div>
    <div class="pn-card-body">
        <p style="font-size:13px; color:var(--muted); margin-top:0;">{{ __('client.services.options_hint') }}</p>
        <form method="POST" action="{{ route('client.services.options.upgrade', $service) }}">
            @csrf
            @foreach($optionGroups as $group)
                @foreach($group->options as $option)
                    @continue($option->subs->isEmpty())
                    <div class="form-group" style="margin-bottom:12px;">
                        <label class="form-label" for="uopt-{{ $option->id }}">{{ $option->displayName() }}</label>
                        @if($option->isQuantity())
                            <input type="number" id="uopt-{{ $option->id }}" name="config_options[{{ $option->id }}]" class="form-control" style="max-width:160px;"
                                   value="{{ $currentOptions[$option->id] ?? ($option->qty_minimum ?? 0) }}"
                                   min="{{ $currentOptions[$option->id] ?? ($option->qty_minimum ?? 0) }}" @if($option->qty_maximum) max="{{ $option->qty_maximum }}" @endif>
                            <small style="color:var(--muted);">{{ display_money_fmt($option->subs->first()?->priceFor($upgradeCycle) ?? 0) }} {{ __('client.cart.per_unit') }}</small>
                        @elseif($option->isCheckbox())
                            <label style="display:flex; align-items:center; gap:8px; font-size:13px;">
                                <input type="checkbox" id="uopt-{{ $option->id }}" name="config_options[{{ $option->id }}]" value="1" @checked(isset($currentOptions[$option->id]))>
                                <span>{{ $option->subs->first()?->displayName() ?? $option->displayName() }} (+{{ display_money_fmt($option->subs->first()?->priceFor($upgradeCycle) ?? 0) }})</span>
                            </label>
                        @else
                            <select id="uopt-{{ $option->id }}" name="config_options[{{ $option->id }}]" class="form-control" style="max-width:320px;">
                                @foreach($option->subs as $sub)
                                <option value="{{ $sub->id }}" @selected((string) ($currentOptions[$option->id] ?? '') === (string) $sub->id)>{{ $sub->displayName() }} · {{ display_money_fmt($sub->priceFor($upgradeCycle)) }}</option>
                                @endforeach
                            </select>
                        @endif
                    </div>
                @endforeach
            @endforeach
            <button type="submit" class="btn btn-primary btn-sm">{{ __('client.services.options_submit') }}</button>
        </form>
    </div>
</div>
@endif

@endsection
