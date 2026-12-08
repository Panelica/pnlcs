@extends('admin.layouts.app')
@section('title', __('admin.clients.merge_title', ['id' => $client->id]))
@section('content')
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>{{ __('admin.clients.merge_title', ['id' => $client->id]) }}</h1>
    <a href="{{ route('admin.clients.show', $client) }}" class="btn btn-default btn-sm">&larr; {{ $client->full_name }}</a>
</div>
<p style="font-size:13px;color:#777;margin-top:-6px;">{{ __('admin.clients.merge_intro', ['id' => $client->id, 'name' => $client->full_name]) }}</p>

<div class="card" style="margin-bottom:15px;">
    <div class="card-body">
        <form method="GET" action="{{ route('admin.clients.merge', $client) }}" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
            <div>
                <label class="form-label" for="merge-into">{{ __('admin.clients.merge_keep') }}</label>
                <input type="text" id="merge-into" name="into" required value="{{ request('into') }}" placeholder="{{ __('admin.clients.merge_keep_placeholder') }}" class="form-control" style="width:280px;">
            </div>
            <button type="submit" class="btn btn-default btn-sm">{{ __('admin.clients.merge_preview') }}</button>
        </form>
        @if($refusal)
        <p style="color:#a94442;margin:10px 0 0;">{{ __('admin.clients.merge_refused_'.$refusal) }}</p>
        @endif
    </div>
</div>

@if($into && $counts !== null)
<div class="card" id="merge-preview">
    <div class="card-header"><span>{{ __('admin.clients.merge_what_moves', ['from' => $client->id, 'into' => $into->id, 'name' => $into->full_name]) }}</span></div>
    <table class="data-table">
        <tbody>
        @foreach($counts as $type => $count)
        <tr><td>{{ __('admin.clients.merge_type_'.$type) }}</td><td style="text-align:right;" data-merge-count="{{ $type }}">{{ number_format($count) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <div class="card-body">
        <ul style="font-size:13px;color:#555;margin:0 0 12px;padding-left:18px;">
            <li>{{ __('admin.clients.merge_note_cards') }}</li>
            <li>{{ __('admin.clients.merge_note_closed', ['id' => $client->id]) }}</li>
            <li>{{ __('admin.clients.merge_note_final') }}</li>
        </ul>
        <form method="POST" action="{{ route('admin.clients.merge.store', $client) }}" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
            @csrf
            <input type="hidden" name="into" value="{{ $into->id }}">
            <div>
                <label class="form-label" for="merge-confirm">{{ __('admin.clients.merge_confirm_label', ['id' => $client->id]) }}</label>
                <input type="text" id="merge-confirm" name="confirm_id" required autocomplete="off" class="form-control" style="width:160px;">
            </div>
            <button type="submit" class="btn btn-danger btn-sm">{{ __('admin.clients.merge_submit') }}</button>
        </form>
    </div>
</div>
@endif
@endsection
