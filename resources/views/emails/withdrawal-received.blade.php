<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
<h2 style="color:#405189;">{{ $companyName }}</h2>

<p>{{ __('email.common.greeting', ['name' => $order->client?->first_name ?? __('email.common.customer')]) }}</p>

<p>{{ __('email.withdrawal.received', ['order' => $order->order_num, 'date' => $order->withdrawal_requested_at->format(date_fmt()), 'time' => $order->withdrawal_requested_at->format('H:i')]) }}</p>

<p>{{ __('email.withdrawal.next') }}</p>

<p style="color:#888;font-size:12px;margin-top:30px;">{{ $companyName }}</p>
</body></html>
