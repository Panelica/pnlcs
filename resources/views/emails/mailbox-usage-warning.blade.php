<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
<h2 style="color:#405189;">{{ $companyName }}</h2>

<p>{{ __('email.common.greeting', ['name' => $client->first_name ?: __('email.common.customer')]) }}</p>

<p>{{ __('email.mailbox_usage_warning.intro', ['service' => trim(($service->product->name ?? '').($service->domain ? ' ('.$service->domain.')' : ''))]) }}</p>

<table style="border-collapse:collapse;width:100%;font-size:14px;">
    <tr>
        <th style="text-align:left;padding:6px 8px;border-bottom:2px solid #ddd;">{{ __('email.mailbox_usage_warning.col_mailbox') }}</th>
        <th style="text-align:right;padding:6px 8px;border-bottom:2px solid #ddd;">{{ __('email.mailbox_usage_warning.col_used') }}</th>
        <th style="text-align:right;padding:6px 8px;border-bottom:2px solid #ddd;">{{ __('email.mailbox_usage_warning.col_limit') }}</th>
        <th style="text-align:right;padding:6px 8px;border-bottom:2px solid #ddd;">%</th>
    </tr>
    @foreach($mailboxes as $mailbox)
    <tr>
        <td style="padding:6px 8px;border-bottom:1px solid #eee;">{{ $mailbox['address'] }}</td>
        <td style="text-align:right;padding:6px 8px;border-bottom:1px solid #eee;">{{ $mailbox['used'] }}</td>
        <td style="text-align:right;padding:6px 8px;border-bottom:1px solid #eee;">{{ $mailbox['limit'] }}</td>
        <td style="text-align:right;padding:6px 8px;border-bottom:1px solid #eee;">{{ $mailbox['percent'] }}%</td>
    </tr>
    @endforeach
</table>

<p>{{ __('email.mailbox_usage_warning.when_full') }}</p>

<p>{{ __('email.mailbox_usage_warning.what_to_do') }}</p>

<p style="color:#888;font-size:12px;margin-top:30px;">{{ $companyName }}</p>
</body></html>
