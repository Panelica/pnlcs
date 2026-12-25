@extends("admin.layouts.app")
@section("title", report_text($title))
@section("content")

<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;">
    <div>
        <h4 style="margin:0;">{{ report_text($title) }}</h4>
        <p style="font-size:13px;color:var(--pn-muted);margin:4px 0 0;">{{ report_text($description ?? '') }}</p>
    </div>
    <div style="display:flex;gap:8px;">
        @if($canExport && count($rows) > 0)
        <a href="{{ route('admin.reports.export', $report->getSlug()) }}?from={{ $from }}&to={{ $to }}&year={{ $year }}&month={{ $month }}" class="btn btn-sm btn-outline">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            {{ __('admin.reports.export_csv') }}
        </a>
        @endif
        <a href="{{ route('admin.reports.index') }}" class="btn btn-sm btn-outline">{{ __("admin.nav.back") }}</a>
    </div>
</div>

@if($hasDateFilter)
<div class="card" style="margin-bottom:16px;">
    <div class="card-body" style="padding:12px 16px;">
        <form method="GET" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <label style="font-size:13px;font-weight:500;">{{ __('admin.reports.from') }}</label>
            <input type="date" name="from" value="{{ $from }}" class="form-input" style="width:auto;">
            <label style="font-size:13px;font-weight:500;">{{ __('admin.reports.to') }}</label>
            <input type="date" name="to" value="{{ $to }}" class="form-input" style="width:auto;">
            <button type="submit" class="btn btn-sm btn-primary">{{ __('admin.reports.generate') }}</button>
        </form>
    </div>
</div>
@endif

@if(in_array($periodFilter ?? null, ['year', 'month'], true))
{{-- Annual Income and Daily Performance read a year or a month; with only a
     date range on the page they could be changed through the address alone. --}}
<div class="card" style="margin-bottom:16px;">
    <div class="card-body" style="padding:12px 16px;">
        <form method="GET" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <label style="font-size:13px;font-weight:500;" for="report-year">{{ __('admin.reports.year') }}</label>
            <input type="number" id="report-year" name="year" value="{{ (int) $year }}" min="2000" max="{{ now()->year + 1 }}" class="form-input" style="width:auto;">
            @if($periodFilter === 'month')
            <label style="font-size:13px;font-weight:500;" for="report-month">{{ __('admin.reports.month') }}</label>
            <select id="report-month" name="month" class="form-input" style="width:auto;">
                @foreach(range(1, 12) as $m)
                <option value="{{ $m }}" @selected((int) $month === $m)>{{ \Carbon\Carbon::create(2000, $m, 1)->translatedFormat('F') }}</option>
                @endforeach
            </select>
            @endif
            <button type="submit" class="btn btn-sm btn-primary">{{ __('admin.reports.generate') }}</button>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-body" style="padding:0;overflow-x:auto;">
        @if(count($rows) > 0)
        <table class="table" style="width:100%;font-size:13px;">
            <thead>
                <tr>
                    @foreach($columns as $col)
                    <th style="padding:10px 14px;background:var(--pn-primary);color:#fff;font-size:12px;font-weight:600;white-space:nowrap;">{{ report_text($col) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                <tr>
                    @php $values = is_object($row) ? array_values((array)$row) : array_values($row); @endphp
                    @foreach($values as $i => $val)
                    <td style="padding:8px 14px;border-bottom:1px solid var(--pn-border);white-space:nowrap;">
                        @if(is_numeric($val) && $val > 100 && !str_contains((string)$val, '-'))
                            {{ number_format((float)$val, is_int($val) ? 0 : 2) }}
                        @else
                            {{-- Only a label the report wrote itself (a metric's name, a status word), never a name or a tag. --}}
                            {{ is_string($val) && in_array($columns[$i] ?? '', ['Metric', 'Status'], true) ? report_text($val) : $val }}
                        @endif
                    </td>
                    @endforeach
                </tr>
                @endforeach
            </tbody>
            @if($totals)
            <tfoot>
                <tr style="font-weight:700;background:var(--pn-body-bg);">
                    @foreach($totals as $t)
                    <td style="padding:10px 14px;border-top:2px solid var(--pn-border);">
                        @if(is_numeric($t) && $t > 100){{ number_format((float)$t, is_int($t) ? 0 : 2) }}@else{{ is_string($t) ? report_text($t) : $t }}@endif
                    </td>
                    @endforeach
                </tr>
            </tfoot>
            @endif
        </table>
        @else
        <div style="text-align:center;padding:48px;">
            <p style="color:var(--pn-muted);">{{ __("admin.no_results") }}</p>
        </div>
        @endif
    </div>
</div>

@if(!empty($summary))
<div class="card" style="margin-top:16px;">
    <div class="card-body" style="padding:0;overflow-x:auto;">
        <table class="table" style="width:100%;font-size:13px;">
            <thead>
                <tr>
                    @foreach(['Metric', 'Value'] as $col)
                    <th style="padding:10px 14px;background:var(--pn-primary);color:#fff;font-size:12px;font-weight:600;white-space:nowrap;">{{ report_text($col) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($summary as $line)
                <tr>
                    <td style="padding:8px 14px;border-bottom:1px solid var(--pn-border);">{{ report_text($line->metric) }}</td>
                    <td style="padding:8px 14px;border-bottom:1px solid var(--pn-border);">{{ is_numeric($line->value) ? number_format((float) $line->value) : $line->value }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if(!empty($notes))
<ul style="margin:16px 0 0;padding-left:18px;list-style:disc;font-size:12px;line-height:1.6;color:var(--pn-muted);">
    @foreach($notes as $note)
    <li>{{ $note }}</li>
    @endforeach
</ul>
@endif

<div style="margin-top:12px;font-size:12px;color:var(--pn-muted);">
    {{ __('admin.reports.footer', ['count' => count($rows), 'date' => now()->format('Y-m-d H:i')]) }}
</div>

@endsection
