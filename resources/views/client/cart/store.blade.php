@extends("client.layouts.app")
@section("title", __("client.order_a_new_product"))
@section("content")

<style>
    .pn-res{list-style:none;margin:0 0 16px;padding:0;flex:1;display:flex;flex-direction:column;gap:6px}
    .pn-res li{display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--text);line-height:1.4}
    .pn-res i{font-size:14px;color:var(--primary);flex:0 0 auto}
</style>


<div class="pn-page-header">
    <div>
        <h1 class="pn-page-title">{{ __('client.store.title') }}</h1>
        <p class="pn-page-subtitle">{{ __('client.store.subtitle') }}</p>
    </div>
    @if(!empty($cart) && count($cart) > 0)
    <a href="{{ route("client.cart.index") }}" class="btn btn-outline">
        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
        {{ __('client.cart.view_cart') }}
    </a>
    @endif
</div>

@if(session("error"))
<div class="pn-alert pn-alert-error mb-16">{{ session("error") }}</div>
@endif

@forelse($groups as $group)
<div class="mb-24">
    <h2 style="font-size:16px;font-weight:700;color:var(--text);margin-bottom:16px;padding-bottom:10px;border-bottom:2px solid var(--border)">{{ $group->name }}</h2>
    @if($group->products->isEmpty())
        <p class="text-muted text-sm">{{ __('client.store.no_products') }}</p>
    @else
        <div class="pn-product-grid">
            @foreach($group->products as $product)
            @php
                $pricedCycles = $product->pricedCycles($currency?->id);
                $startingCycle = (string) array_key_first($pricedCycles);
                $startingPrice = $startingCycle === '' ? null : $product->startingPriceFor($startingCycle, $currency?->id);
            @endphp
            <div class="pn-card pn-product-card {{ $product->is_featured ? "featured" : "" }}">
                @if($product->is_featured)
                    <div class="pn-popular">{{ __('client.store.most_popular') }}</div>
                @endif
                <div style="font-size:15px;font-weight:700;color:var(--primary);margin-bottom:8px">{{ $product->name }}</div>
                @if($startingPrice !== null && $product->pay_type === 'free')
                    {{-- A free product says so, not "$0.00 /monthly". --}}
                    <div class="pn-product-price">{{ __('common.billing.free') }}</div>
                @elseif($startingPrice !== null)
                    <div class="pn-product-price">{{ $product->pricedByOptions() ? __('client.cart.price_from', ['price' => display_money_fmt($startingPrice)]) : display_money_fmt($startingPrice) }} <span class="cycle">/{{ $startingCycle }}</span></div>
                @else
                    <div class="pn-product-price">{{ __('client.store.contact_us') }}</div>
                @endif
                @if($product->hasDescription())
                    {{-- A bounded plain excerpt, as the listing has always shown: one product with a long description must not stretch every card in the grid. The formatted description is on the configure page. --}}
                    <div style="font-size:13px;color:var(--muted);line-height:1.65;margin:12px 0 10px">{{ Str::limit($product->descriptionText(), 120) }}</div>
                @endif
                {{-- What the plan actually gives, read from the product's own
                     limits rather than typed in by hand, so the card cannot
                     drift away from what the panel will enforce. --}}
                @php $res = $product->resourceSummary(); @endphp
                @if($res)
                    <ul class="pn-res">
                        @foreach($res as $r)
                        <li><i class="{{ $r['icon'] }}"></i>{{ $r['text'] }}</li>
                        @endforeach
                    </ul>
                @else
                    <div style="flex:1;margin-bottom:16px"></div>
                @endif
                @if($product->outOfStock())
                    <span class="btn btn-outline" style="justify-content:center;text-align:center;opacity:.65;cursor:default">
                        {{ __('client.cart.out_of_stock') }}
                    </span>
                @else
                <a href="{{ route("client.store.configure", $product) }}" class="btn {{ $product->is_featured ? "btn-accent" : "btn-primary" }}" style="justify-content:center;text-align:center">
                    {{ __('client.store.order_now') }} &rarr;
                </a>
                @endif
            </div>
            @endforeach
        </div>
    @endif
</div>
@empty
<div class="pn-card">
    <div class="pn-empty">
        <div class="pn-empty-icon">&#128722;</div>
        <p>{{ __('client.store.no_products_at_all') }}</p>
    </div>
</div>
@endforelse

@endsection
