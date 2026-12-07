<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
<h2 style="color:#405189;">{{ $companyName }}</h2>

<p>{{ __('email.common.greeting', ['name' => $creditNote->client?->first_name ?? __('email.common.customer')]) }}</p>

<p>{{ __('email.credit_note.issued', ['invoice' => $invoice?->invoice_num ?? '', 'date' => $invoice?->date?->format(date_fmt()) ?? '']) }}</p>

<table style="width:100%;border-collapse:collapse;margin:20px 0;">
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.credit_note.number') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $creditNote->invoice_num ?? $creditNote->id }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.invoice_created.amount') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ dual_money_fmt(abs((float) $creditNote->total), $creditNote) }}</td></tr>
</table>

<p>{{ __('email.credit_note.attached') }}</p>

@include('emails.partials.action', ['url' => route('client.invoices.show', $creditNote->id), 'label' => __('email.credit_note.view')])

<p style="color:#888;font-size:12px;margin-top:30px;">{{ $companyName }}</p>
</body></html>
