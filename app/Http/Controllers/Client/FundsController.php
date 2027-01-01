<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ResolvesClient;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\InvoiceService;
use App\Services\Module\ModuleRegistry;
use App\Support\BusinessClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FundsController extends Controller
{
    public function __construct(private readonly BusinessClock $clock) {}

    use ResolvesClient;

    public function index()
    {
        // r118-funds: the same question the checkout and the invoice page ask -
        // switched on, and holding the keys it authenticates with. This page
        // used to list every gateway that had ever had a setting saved.
        $gateways = collect(app(ModuleRegistry::class)->usableGateways())->sort()->values();

        // The balance being topped up: the current account's clients.credit.
        $accountCredit = (float) ($this->currentClient()?->credit ?? 0);

        return view('client.funds.index', compact('gateways', 'accountCredit') + $this->rateContext());
    }

    /**
     * The rate and currencies used when adding funds.
     *
     * The customer pays in the billing currency and the balance is kept in
     * the shop currency - every price is in it, and keeping the balance in
     * the billing currency would mean one more conversion the other way on
     * every sale. Which bulletin the rate came from is shown to the customer;
     * they should not be asked to pay in without seeing how their money will
     * be converted.
     *
     * @return array<string, mixed>
     */
    private function rateContext(): array
    {
        $shop = \App\Models\Currency::getDefault();

        // The customer's own currency first (CustomerCurrency): the invoice
        // this raises is billed in it, so the form asks in it too, at the
        // rate the invoice will be stamped with.
        $own = \App\Support\CustomerCurrency::forClient($this->currentClient());

        if ($own) {
            $official = strtoupper($own->code) === 'TRY';

            return [
                'shopCurrency'    => $shop,
                'billingCurrency' => $own,
                'exchangeRate'    => \App\Support\CustomerCurrency::rateOf($own),
                // The official-source settings describe the lira rate only.
                'rateSource'      => $official ? (\App\Models\Setting::get('ExchangeRateSource') ?: null) : null,
                'rateDate'        => $official ? (\App\Models\Setting::get('ExchangeRateDate') ?: null) : null,
                'rateBulletin'    => $official ? (\App\Models\Setting::get('ExchangeRateBulletin') ?: null) : null,
            ];
        }

        $code = (string) \App\Models\Setting::get('BillingCurrency', '');
        $billing = $code !== '' ? \App\Models\Currency::where('code', $code)->first() : null;

        // The shop already bills in its own currency: no conversion, the form is in the shop currency.
        $rate = ($billing && $shop && strtoupper($billing->code) !== strtoupper($shop->code) && (float) $billing->rate > 0)
            ? (float) $billing->rate
            : null;

        return [
            'shopCurrency'    => $shop,
            'billingCurrency' => $rate !== null ? $billing : null,
            'exchangeRate'    => $rate,
            'rateSource'      => \App\Models\Setting::get('ExchangeRateSource') ?: null,
            'rateDate'        => \App\Models\Setting::get('ExchangeRateDate') ?: null,
            'rateBulletin'    => \App\Models\Setting::get('ExchangeRateBulletin') ?: null,
        ];
    }

    public function store(Request $request)
    {
        $ctx = $this->rateContext();
        $rate = $ctx['exchangeRate'];

        // The entered amount is in the currency the customer pays in: the
        // billing currency if there is one, the shop currency otherwise. The
        // minimum has to be in that currency too - 5 of one is not 5 of the other.
        $minimum = $rate !== null ? funds_round_preset(5 * $rate) : 5;
        $maximum = $rate !== null ? funds_round_preset(10000 * $rate) : 10000;

        $validated = $request->validate([
            'amount'         => "required|numeric|min:{$minimum}|max:{$maximum}",
            'payment_method' => 'required|string|max:50',
        ]);

        $paidAmount = (float) $validated['amount'];

        // What reaches the invoice and the balance is always in the shop currency.
        $validated['amount'] = $rate !== null
            ? round($paidAmount / $rate, 2)
            : $paidAmount;

        $client = $this->currentClient();

        if (!$client) {
            return back()->with('error', __('messages.error.no_client_account_found_please_contact_support'));
        }

        // A row in the settings table only means somebody opened the form once.
        // Taking money through a gateway on that basis leaves the customer at a
        // payment page that cannot charge them.
        $gateway = $validated['payment_method'];

        if (! in_array($gateway, app(ModuleRegistry::class)->usableGateways(), true)) {
            return back()->with('error', __('messages.error.gateway_not_configured', ['gateway' => ucfirst($gateway)]));
        }

        // The number and the type must agree: generateInvoiceNumber() uses the
        // default type, so an invoice left on the column default ('vat') got a
        // PRO- number while rendering as an ordinary VAT invoice. A top-up is a
        // payment on account, so under the proforma scheme it is a proforma.
        $type = app(InvoiceService::class)->orderType();

        $invoice = Invoice::create([
            'client_id'      => $client->id,
            // Freeze the buyer alongside the money (issue #7)
            ...Invoice::buyerSnapshotFrom($client),
            'invoice_num'    => app(InvoiceService::class)->generateInvoiceNumber($type),
            'type'           => $type,
            'date'           => $this->clock->today(),
            'due_date'       => $this->clock->today(),
            'subtotal'       => $validated['amount'],
            'credit'         => 0,
            'tax'            => 0,
            'tax2'           => 0,
            'total'          => $validated['amount'],
            'tax_rate'       => 0,
            'tax_rate2'      => 0,
            'status'         => 'unpaid',
            'payment_method' => $gateway,
        ]);

        // The description carries the rate that was applied: a customer
        // looking at the invoice six months later should be able to see why
        // their 1000 became 20.76.
        $description = $rate !== null
            ? Invoice::addFundsDescription($paidAmount, (string) $ctx['billingCurrency']->code, $rate, trim(($ctx['rateSource'] ?? '') . ' ' . ($ctx['rateDate'] ?? '')))
            : Invoice::addFundsDescription();

        InvoiceItem::create([
            'invoice_id'  => $invoice->id,
            'client_id'   => $client->id,
            'type'        => 'AddFunds',
            'description' => $description,
            'amount'      => $validated['amount'],
            'taxed'       => false,
        ]);

        return redirect()->route('client.invoices.show', $invoice)
            ->with('success', __('messages.success.invoice_created_please_complete_payment_to_add_fun'));
    }
}
