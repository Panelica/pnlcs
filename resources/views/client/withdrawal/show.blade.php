@extends('client.layouts.app')

@section('title', __('client.withdrawal.title'))

@section('content')
<div class="pn-card" style="max-width:720px;">
    <div class="pn-card-header"><h2 style="margin:0;font-size:18px;">{{ __('client.withdrawal.title') }}</h2></div>
    <div class="pn-card-body" style="font-size:14px;line-height:1.6;">
        <p>{{ __('client.withdrawal.intro', ['order' => $order->order_num, 'date' => $order->created_at->format(date_fmt()), 'until' => $until->format(date_fmt())]) }}</p>

        <ul>
            @foreach($order->services as $service)
                <li>{{ $service->product?->name }}{{ $service->domain ? ' — '.$service->domain : '' }}</li>
            @endforeach
            @foreach($order->domains as $domain)
                <li>{{ $domain->domain }}</li>
            @endforeach
        </ul>

        <p style="color:var(--muted);">{{ __('client.withdrawal.excluded') }}</p>
        <p style="color:var(--muted);">{{ __('client.withdrawal.what_happens') }}</p>

        <form method="POST" action="{{ route('client.withdrawal.store', $order) }}">
            @csrf
            <button type="submit" class="pn-btn pn-btn-danger">{{ __('client.withdrawal.confirm') }}</button>
            <a href="{{ route('client.home') }}" class="pn-btn" style="margin-left:8px;">{{ __('client.withdrawal.back') }}</a>
        </form>
    </div>
</div>
@endsection
