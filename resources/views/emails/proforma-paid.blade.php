<!DOCTYPE html>
<html><head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;">
<h2 style="color:#405189;">{{ $companyName }}</h2>

<p>{{ __('email.common.greeting', ['name' => $invoice->client?->first_name ?? __('email.common.customer')]) }}</p>

<p>{{ __('email.proforma_paid.received', ['proforma' => $invoice->invoice_num ?? $invoice->id]) }}</p>
<p>{{ __('email.proforma_paid.vat_ready', ['invoice' => $vatInvoice->invoice_num ?? $vatInvoice->id]) }}</p>

<table style="width:100%;border-collapse:collapse;margin:20px 0;">
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.proforma_paid.proforma_number') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $invoice->invoice_num ?? $invoice->id }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.proforma_paid.vat_invoice_number') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $vatInvoice->invoice_num ?? $vatInvoice->id }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.invoice_paid.amount_paid') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ dual_money_fmt($invoice->total, $invoice) }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.invoice_paid.transaction_id') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $transactionId ?? 'N/A' }}</td></tr>
<tr><td style="padding:8px;border-bottom:1px solid #eee;"><strong>{{ __('email.invoice_paid.payment_date') }}</strong></td><td style="padding:8px;border-bottom:1px solid #eee;">{{ $invoice->date_paid?->format(date_fmt()) ?? now()->format(date_fmt()) }}</td></tr>
</table>

@include('emails.partials.action', ['url' => route('client.invoices.show', $vatInvoice->id), 'label' => __('email.common.view_invoice')])

<p style="color:#888;font-size:12px;margin-top:30px;">{{ $companyName }}</p>
</body></html>
