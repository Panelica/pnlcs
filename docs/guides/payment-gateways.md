# Payment Gateways

A **gateway** is how you get paid. At least one must be enabled before real
customers can order. Configure them under **Setup → Payment Gateways**: open a
gateway, fill in its keys, save and enable it.

!!! tip "Test before you take real money"
    Every card gateway below has a test or sandbox mode. Place a test order,
    pay it in test mode, and check that the invoice becomes *Paid* and, if you
    sell hosting, that the service is provisioned. Then switch to live keys.
    Checkout must run over HTTPS.

## What each gateway asks for

| Gateway | Fields | Webhook |
|---|---|---|
| **Stripe** | Publishable Key, Secret Key, Webhook Signing Secret | `/gateway/stripe/webhook` |
| **PayPal** | PayPal Email, Client ID, Client Secret, Sandbox Mode, Charge in the invoice's billing currency | `/gateway/paypal/webhook` |
| **Authorize.Net** | API Login ID, Transaction Key, Client Key (Accept.js), Test Mode | `/gateway/authorize/webhook` |
| **Mollie** | Mollie API Key, Test Mode, Charge in the invoice's billing currency | `/gateway/mollie/webhook` |
| **Razorpay** | Key ID, Key Secret, Webhook Secret, Test Mode | `/gateway/razorpay/webhook` |
| **Tpay** (Poland) | Open API Client ID, Open API Client Secret, Security Code, Sandbox Mode | `/gateway/tpay/webhook` |
| **iyzico** (Turkey) | API key, Secret key, Sandbox, Instalments offered, Payment group, Let the customer store their card | none: the result comes back with the customer from iyzico's page |
| **Bank Transfer** | Account holder, up to several banks (name, IBAN or account number, sort code, SWIFT/BIC), an additional note | none: you confirm payments by hand |
| **Stapleport Collect** | Gateway origin, Merchant ID, Shared secret, Sandbox | `/gateway/stapleport/callback` |

A gateway is offered at checkout only once every required field has a value
and it is enabled. An enabled gateway that is missing one says **Not offered**
on its card, and the card names the fields to fill in.

## Webhooks

Card gateways confirm a payment by calling PNLCS back. In the provider's
dashboard, set the webhook address to your PNLCS address followed by the path
in the table, for example:

```
https://example.com/gateway/stripe/webhook
```

For **Stripe**, copy the signing secret the dashboard shows for that endpoint
into **Webhook Signing Secret**. Without it every incoming webhook is refused,
because an unsigned one could claim any invoice was paid. PayPal payments are
also re-checked with PayPal directly before an invoice is marked paid.

## Stapleport Collect

This optional gateway accepts one-time USDT payments on BNB Smart Chain.
Enable it only for a USD shop billing in USD without conversion. The merchant
accepts one USDT per dollar of the outstanding balance. A $12.50 balance
therefore requests 12.50 USDT. Wallet network fees and Collect settlement
costs may apply. Payment confirmation covers the invoice address. Check
settlement to your treasury separately.

1. Run a dedicated [Collect EPay 0.1.0 gateway](https://collect.stapleport.com/downloads/stapleport-collect-epay-0.1.0.zip)
   with Node.js 24. Follow its README to install the SDK and configure a
   persistent SQLite database, your public treasury address and HTTPS.
   Keep private wallet keys off both servers.
2. Start with `EPAY_NETWORK=sp-testnet`. Set `EPAY_NOTIFY_URL` to
   `https://panel.example.org/gateway/stapleport/callback` and `EPAY_RETURN_URL`
   to `https://panel.example.org/client/invoices`. Replace the panel address
   with your canonical HTTPS URL. Allow direct GET notifications over public
   IPv4. Disable caching and redact query strings and request bodies in logs.
3. In **Setup → Payment Gateways → Stapleport Collect**, enter the gateway's
   `EPAY_ORIGIN` (e.g. `https://pay.example.org` without a trailing slash),
   `EPAY_PID` (1–12 digits, no leading zero) and `EPAY_KEY` (generate 32
   random bytes encoded as hex). Leave **Sandbox** on and enable the gateway.
   Open an unpaid USD invoice and try checkout. Test USDSP leaves the invoice
   unpaid, even after a successful test transfer.
4. For live payments, use a separate `EPAY_NETWORK=bsc` instance with its own
   database, origin, merchant ID and secret. Update those settings in PNLCS
   and switch **Sandbox** off. Keep the gateway and its key available while
   orders are outstanding.

!!! warning "Wallet alerts"
    Coinbase Wallet has previously shown a warning for a domain associated
    with Stapleport. If a wallet warns you, stop and verify the domain,
    network and destination independently before proceeding.

The customer submits a signed form to the gateway. The browser return only
shows the invoice list. PNLCS verifies the notification and queries both order
numbers before recording a live payment. Retrying an unchanged invoice opens
the same checkout. For expired orders, changed balances or delayed payments,
compare both ledgers before requesting another payment. Refunds are manual.
Verify the recipient and the amount paid in USDT. Send the refund separately,
then clear **Refund via gateway** when recording it in PNLCS.

## Stripe

1. In the [Stripe dashboard](https://dashboard.stripe.com), copy the
   **Publishable key** and **Secret key** (test mode first).
2. Add a webhook endpoint `https://example.com/gateway/stripe/webhook`, and copy
   its signing secret.
3. Paste all three into **Setup → Payment Gateways → Stripe** and enable it.

Test card: `4242 4242 4242 4242`, any future expiry, any CVC.

**Charge in the invoice's billing currency** (off by default). When customers
are billed in another currency (**Setup → Currencies**), Stripe can charge the
card in that currency, at the rate on the invoice, instead of in the shop
currency. The customer's statement then shows the amount on their invoice,
not one their bank converted. The payment is still recorded in the shop
currency, and a refund goes back in the currency the card was charged in.
Stripe must support the currency for your account, and it converts the payout
to your account's currency at its own rate. Renewals charged automatically
from a stored card follow the same setting.

## Mollie

1. In the [Mollie dashboard](https://my.mollie.com), copy an **API key** (test
   key first).
2. Paste it into **Setup → Payment Gateways → Mollie** and enable it. Mollie
   calls `https://example.com/gateway/mollie/webhook` by itself; there is
   nothing to register.

**Charge in the invoice's billing currency** works as it does for Stripe: an
invoice billed in another currency is charged in that currency at the rate on
the invoice, recorded in the shop currency, and refunded in the currency it was
paid in. Mollie must accept the currency (it takes PLN, GBP, CHF, USD and
others, not TRY).

## PayPal

1. Create an app on the [PayPal Developer](https://developer.paypal.com) portal
   and copy its **Client ID** and **Secret** (sandbox first).
2. Fill them in under **Setup → Payment Gateways → PayPal**, choose sandbox or
   live, and enable it.
3. Point a PayPal webhook at `https://example.com/gateway/paypal/webhook`.

**Charge in the invoice's billing currency** works as it does for Stripe: an
invoice billed in another currency is charged in that currency at the rate on
the invoice, by the PayPal buttons and by automatic renewals, recorded in the
shop currency, and refunded in the currency it was paid in. PayPal must take
the currency (it takes PLN, GBP, CHF, USD and others, not TRY), and your PayPal
account must accept payments in it under **Payment receiving preferences**;
otherwise they wait as pending, the customer is told the payment did not go
through, and once you accept one in PayPal you record it on the invoice
yourself. A payment in the shop currency is still taken at face value, and
anything paid above what the invoice owed is converted at today's rate, not
the invoice's.

## Bank Transfer

1. Enable **Bank Transfer** and enter the bank details customers see at
   checkout.
2. After paying, a customer can send a **payment notification** from the
   invoice, with a receipt if they like.
3. You review it under **Billing → Payment Notifications** and approve it: the
   invoice is marked paid and whatever waits on it (provisioning, for example)
   runs.

## Stored cards and automatic payment

Stripe, iyzico and PayPal can store a customer's card at the gateway and
charge it for renewals. Settings are under **Setup → General Settings →
Automatic Payment**. Card numbers never pass through PNLCS: the customer
enters them on the gateway's own form.

While automatic payment is on, an open invoice also lists the customer's
stored cards, each with a **Pay with** button. The card is charged now, the
way a renewal is: one attempt at a time and recorded once, and if the bank
asks the cardholder to confirm, the invoice page offers that step. Add Funds
invoices and payments for several invoices are paid with the form, not a
stored card.

## Refunds

A paid invoice can be refunded, fully or in part, from its page in the admin
area. Most payments go back through the gateway. Refund bank transfers and
Stapleport Collect payments outside PNLCS and record them as offline refunds.

**Refunds and disputes made at the gateway** are picked up by the webhook, so
the invoice does not stay *Paid* when you refund from the gateway's own
dashboard. This works for Stripe (`charge.refunded`, `charge.dispute.created`,
`charge.dispute.closed`), PayPal (`PAYMENT.CAPTURE.REFUNDED`, plus alerts for
reversals and disputes), Mollie (refunds and chargebacks, sent to the webhook
it already calls) and Razorpay (`refund.processed`, `payment.dispute.lost`).

- In Stripe, add `charge.refunded`, `charge.dispute.created` and
  `charge.dispute.closed` to the events your webhook endpoint listens to. In
  PayPal, subscribe the webhook to `PAYMENT.CAPTURE.REFUNDED`,
  `PAYMENT.CAPTURE.REVERSED` and `CUSTOMER.DISPUTE.CREATED`. In Razorpay,
  enable `refund.processed` and `payment.dispute.lost`.
- A refund is recorded once, by the gateway's refund id, so a refund started
  from PNLCS and then announced by the gateway is not counted twice.
- A dispute that is opened only notifies staff (event **payment.disputed**,
  under **Setup → Notifications**). The books change when it is lost, and the
  amount is then recorded as a refund. A dispute that is won changes nothing.
- Authorize.Net, Tpay and iyzico do not report refunds this way; refund those
  from PNLCS.

With **Issue a credit note on refund** on (**Setup → General Settings**,
`CreditNoteOnRefund`, off by default), a refund on a numbered VAT invoice also
issues its credit note: an invoice in the same series with the invoice's lines
in the negative (each in proportion for a partial refund), paid as it is
issued, naming the invoice it credits in its notes and linked to it on both
admin pages. The credit notes on one invoice never add up to more than the
invoice. A refund on a paid proforma credits the VAT invoice issued from it;
a proforma with no VAT invoice gets none. The customer receives the credit
note by email as a PDF, through the **Credit Note** email template. If the
credit note cannot be issued, the refund still stands and the error is logged.
