@extends('admin.layouts.app')
@section('title', __('messages.ksef.imported_invoice'))
@section('content')

<div class="page-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
    <div>
        <h1 style="margin:0;">{{ $imported->invoice_number ?: $imported->ksef_number }}</h1>
        <p style="margin:4px 0 0;font-size:13px;color:var(--pn-muted);">{{ $imported->ksef_number }}</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        @if(filled($imported->xml))
            <a href="{{ route('admin.ksef.imported.xml', $imported) }}" class="btn btn-default btn-sm">{{ __('messages.ksef.download_xml') }}</a>
        @endif
        <a href="{{ route('admin.ksef.index', ['tab' => $imported->direction === 'sales' ? 'sales' : 'costs', 'year' => $imported->issue_date?->year ?? now()->year, 'month' => $imported->issue_date?->month ?? now()->month]) }}" class="btn btn-default btn-sm">{{ __('messages.ksef.back') }}</a>
    </div>
</div>

@php($displayAmount = function ($value, string $key) use ($document) {
    $doc = (float) ($document['totals'][$key] ?? 0);
    return ($value === null || ((float) $value == 0.0 && $doc > 0)) ? ($doc > 0 ? $doc : $value) : (float) $value;
})
<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <table class="data-table" style="width:100%;">
            <tbody>
                <tr><th style="width:220px;">{{ __('messages.ksef.direction') }}</th><td>{{ $imported->direction === 'sales' ? __('messages.ksef.tab_sales') : __('messages.ksef.tab_costs') }}</td></tr>
                <tr><th>{{ __('messages.ksef.invoice_number') }}</th><td>{{ $imported->invoice_number ?: '—' }}</td></tr>
                <tr><th>{{ __('messages.ksef.issue_date') }}</th><td>{{ $imported->issue_date?->format(date_fmt()) ?? '—' }}</td></tr>
                <tr><th>{{ __('messages.ksef.seller') }}</th><td>{{ $imported->seller_name ?: '—' }} @if($imported->seller_nip)<span style="color:var(--pn-muted);">({{ $imported->seller_nip }})</span>@endif</td></tr>
                <tr><th>{{ __('messages.ksef.buyer') }}</th><td>{{ $imported->buyer_name ?: '—' }} @if($imported->buyer_nip)<span style="color:var(--pn-muted);">({{ $imported->buyer_nip }})</span>@endif</td></tr>
                <tr><th>{{ __('messages.ksef.net') }}</th><td>{{ $displayAmount($imported->net, 'net') !== null ? number_format((float) $displayAmount($imported->net, 'net'), 2, ',', ' ') : '—' }} {{ $imported->currency }}</td></tr>
                <tr><th>{{ __('messages.ksef.vat') }}</th><td>{{ $displayAmount($imported->vat, 'vat') !== null ? number_format((float) $displayAmount($imported->vat, 'vat'), 2, ',', ' ') : '—' }} {{ $imported->currency }}</td></tr>
                <tr><th>{{ __('messages.ksef.gross') }}</th><td>{{ $displayAmount($imported->gross, 'gross') !== null ? number_format((float) $displayAmount($imported->gross, 'gross'), 2, ',', ' ') : '—' }} {{ $imported->currency }}</td></tr>
                <tr><th>{{ __('messages.ksef.imported_at') }}</th><td>{{ $imported->imported_at?->format(date_fmt().' H:i') ?? '—' }}</td></tr>
            </tbody>
        </table>
    </div>
</div>

@php($currency = $document['currency'] ?? $imported->currency)
@php($hasDiscount = collect($document['items'])->contains(fn ($item) => $item['discount'] !== null))
<div class="card" style="margin-bottom:16px;">
    <div class="card-header"><strong>{{ __('messages.ksef.invoice_items') }}</strong></div>
    <div class="card-body" style="padding:0;">
        @if(empty($document['items']))
            <p style="color:var(--pn-muted);margin:14px;">{{ filled($imported->xml) ? __('messages.ksef.no_items_in_xml') : __('messages.ksef.xml_missing') }}</p>
        @else
            <div style="overflow-x:auto;">
                <table style="width:100%;font-size:13px;border-collapse:collapse;">
                    <tr>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_no') }}</th>
                        <th style="padding:8px;text-align:left;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_name') }}</th>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_quantity') }}</th>
                        <th style="padding:8px;text-align:left;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_unit') }}</th>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_unit_price') }}</th>
                        @if($hasDiscount)
                            <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_discount') }}</th>
                        @endif
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.net') }}</th>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.item_vat_rate') }}</th>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.vat') }}</th>
                        <th style="padding:8px;text-align:right;color:var(--pn-muted);border-bottom:1px solid var(--border);">{{ __('messages.ksef.gross') }}</th>
                    </tr>
                    @foreach($document['items'] as $item)
                        <tr style="background:{{ $loop->even ? '#f8fafc' : 'transparent' }};">
                            <td style="padding:8px;text-align:right;">{{ $item['line_no'] ?? $loop->iteration }}</td>
                            <td style="padding:8px;">
                                {{ $item['name'] ?? '—' }}
                                @if($item['gtu'])
                                    <div style="font-size:11px;color:var(--pn-muted);">{{ $item['gtu'] }}</div>
                                @endif
                            </td>
                            <td style="padding:8px;text-align:right;">{{ $item['quantity'] !== null ? rtrim(rtrim(number_format($item['quantity'], 2, ',', ' '), '0'), ',') : '—' }}</td>
                            <td style="padding:8px;">{{ $item['unit'] ?? '—' }}</td>
                            <td style="padding:8px;text-align:right;">{{ $item['unit_price'] !== null ? number_format($item['unit_price'], 2, ',', ' ') : '—' }}</td>
                            @if($hasDiscount)
                                <td style="padding:8px;text-align:right;">{{ $item['discount'] !== null ? number_format($item['discount'], 2, ',', ' ') : '—' }}</td>
                            @endif
                            <td style="padding:8px;text-align:right;">{{ $item['net'] !== null ? number_format($item['net'], 2, ',', ' ') : '—' }}</td>
                            <td style="padding:8px;text-align:right;">{{ $item['vat_rate'] !== null ? $item['vat_rate'].'%' : '—' }}</td>
                            <td style="padding:8px;text-align:right;">{{ $item['vat'] !== null ? number_format($item['vat'], 2, ',', ' ') : '—' }}</td>
                            <td style="padding:8px;text-align:right;">{{ $item['gross'] !== null ? number_format($item['gross'], 2, ',', ' ') : '—' }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight:600;background:#f8f9fa;">
                        <td colspan="{{ $hasDiscount ? 6 : 5 }}" style="padding:8px;text-align:right;">{{ __('messages.ksef.items_total') }}</td>
                        <td style="padding:8px;text-align:right;">{{ number_format($document['totals']['net'], 2, ',', ' ') }}</td>
                        <td></td>
                        <td style="padding:8px;text-align:right;">{{ number_format($document['totals']['vat'], 2, ',', ' ') }}</td>
                        <td style="padding:8px;text-align:right;">{{ number_format($document['totals']['gross'], 2, ',', ' ') }} {{ $currency }}</td>
                    </tr>
                </table>
            </div>
        @endif
    </div>
</div>

<details class="card" style="margin:0;">
    <summary class="card-header" style="cursor:pointer;font-weight:600;">{{ __('messages.ksef.xml') }}</summary>
    <div class="card-body">
        @if(filled($imported->xml))
            <pre style="max-height:600px;overflow:auto;background:#f8f9fa;border:1px solid var(--border);border-radius:4px;padding:14px;font-size:12px;white-space:pre-wrap;">{{ $imported->xml }}</pre>
        @else
            <p style="color:var(--pn-muted);margin:0;">{{ __('messages.ksef.xml_missing') }}</p>
        @endif
    </div>
</details>
@endsection
