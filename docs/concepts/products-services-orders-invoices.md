# Products, Services, Orders & Invoices

These four objects are the heart of PNLCS. Understanding how they relate is the
single most useful thing you can learn.

## Product — what you sell

A **product** is an entry on your price list. It defines:

- A **name** and **group** (category)
- Which **server + module** it provisions on (or *Custom* / *None*)
- **Auto-setup** — when the account is created (on order / on payment / manual)
- **Pricing** per billing cycle (monthly, quarterly, annually, biennially…),
  and per **term of months** for a length no cycle is named after - seven
  months, say. A named cycle's price lives in its own column on `pricing`; a
  term's lives in `product_terms`. Either way the shop offers it, dates the
  service by its length and renews it for the same length. The Panelica
  Licences page sells all twelve terms Central sells this way.
- Optional **configurable options**, **add-ons**, welcome email, and stock limits.
  With **Priced by its configurable options** ticked beside the prices, the
  product may cost 0 by itself and the options make the price: an order with no
  paid option is refused, the store shows "from" the cheapest order, and staff
  or the API give a price of their own when they place one

A product is a *template*. Nothing is billed or provisioned until a customer
actually orders it.

## Order — the act of buying

When a customer checks out, PNLCS creates an **order**. The order:

- Records who bought, what, and at what price
- Generates an **invoice** for the total
- Creates a **pending service** for each hosting/VPS item and a **pending
  domain** for each domain item

In the EU a consumer can withdraw from a distance contract within 14 days, and
for contracts concluded from 19 June 2026 the seller must offer an online way
to do it (Directive (EU) 2023/2673). With **Online withdrawal for consumers**
on (Settings → General → Terms and Privacy, off by default), a private customer sees
"withdraw from the contract here" in the client area for 14 days from each
order, until midnight of the fourteenth day. A page names the order and what
it covers; confirming records when and from which IP address the withdrawal
arrived, opens a high-priority ticket for staff, and emails the customer at
once with the date and time (the **Withdrawal Received** template, which
cannot be switched off). Nothing is closed or refunded by itself: staff decide
what the withdrawal covers and act on the ticket.

Order statuses:

| Status | Meaning |
|--------|---------|
| **Pending** | Placed, waiting to be accepted (usually waiting for payment) |
| **Active** | Accepted — services have been activated/provisioned |
| **Cancelled** | Called off; related services cancelled |
| **Fraud** | Flagged as fraudulent; services suspended |

Cancelling an order closes its invoice only when it is not paid in full. A
paid invoice stays paid, and the money is owed back: staff are told by email
and through the `order.refund_due` notification event, and the order page says
how much is owed until the refund is recorded on the invoice.

## Invoice — the bill

An **invoice** is generated for the order and later for each renewal. It carries
line items, tax, credit applied and a status:

| Status | Meaning |
|--------|---------|
| **Unpaid** | Awaiting payment |
| **Partially Paid** | Some money received, a balance remains |
| **Payment Pending** | A customer reported an offline (bank transfer) payment, awaiting your approval |
| **Paid** | Settled in full |
| **Overdue** | Past its due date, still unpaid |
| **Cancelled** | Voided |
| **Refunded** | Money returned |

**Paying an invoice is the trigger** for almost everything: it accepts the
order, activates and provisions the service, credits affiliates, and sends the
welcome email.

## Service — what the customer owns

Once an order is accepted, each hosting item becomes an **active service** — the
live account. A service has:

- Its own **status**: *Pending*, *Active*, *Suspended*, *Terminated*, *Cancelled*
- Its own **billing cycle** and **next due date**
- A link to the **server** it lives on and the **username** on that server

The service is what **renews**. As the next due date approaches, PNLCS
generates a renewal invoice (14 days before the due date by default; change it
under **Setup → General Settings → Invoices**, *Raise renewal invoices*); if it
goes unpaid past your grace period, the service is **suspended**, and
eventually **terminated**.

## How they flow together

```
Product (your price list)
   │  customer orders
   ▼
Order (Pending) ──creates──▶ Invoice (Unpaid)
                                  │  customer pays
                                  ▼
Order (Active) ──activates──▶ Service (Active) ──provisioned on──▶ Server
                                  │
                                  │  each billing cycle
                                  ▼
                             Renewal Invoice ──unpaid too long──▶ Suspend ──▶ Terminate
```

## Common questions

**Why do I have both an "order" and a "service"?**
The order is the one-time purchase event. The service is the ongoing product
the customer owns, which keeps billing long after the order is history.

**Why is my service "Pending" and not "Active"?**
The order hasn't been accepted yet — usually because the invoice is still
unpaid, or the product's auto-setup is set to *manual*. See
[The Billing Lifecycle](billing-lifecycle.md).

**A customer paid but nothing was provisioned.**
Check the product has a **server + module** assigned and auto-setup is *on
payment*. See [Provisioning failed](../troubleshooting/common-issues.md#provisioning-did-not-happen).
