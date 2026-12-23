# The Billing Lifecycle

This page explains what PNLCS does *on its own*, on a schedule, without you
lifting a finger — how a service goes from active to renewed, or from unpaid to
suspended to terminated.

!!! important "This all depends on the cron runner"
    Every automated step below is driven by the scheduled task runner. If cron
    isn't running, none of this happens. See
    [Scheduled Commands](../reference/scheduled-commands.md).

## Recurring billing

Each active service has a **next due date**. Ahead of that date, PNLCS
automatically generates a **renewal invoice** and emails it to the customer.

Supported cycles: monthly, quarterly, semi-annually, annually, biennially,
triennially.

How early is set under **Setup → General Settings → Invoices → Raise renewal
invoices (days before due)**, 14 by default. Each renewal is invoiced on its
own day, so a customer whose services and domains renew on different dates gets
an invoice for each.

### One invoice a month

Set **Consolidated billing day** to a day of the month (1–28) to bill each
customer once a month instead. On that day every service, addon and domain due
before the same day next month, plus the days set above, goes on one invoice
per customer, due after **Invoice due days**. With the 1st and 0 days, the
invoice raised on 1 December covers everything renewing in December. With the
1st and 31 days, it covers January too, so customers pay a month ahead.

Between billing days PNLCS raises only what would otherwise be invoiced late:
a renewal due before the next billing day that was not there on the last one,
such as a service ordered since. It is invoiced at the usual lead, no earlier.

**Billing day reaches ahead (months)** counts in whole calendar months instead
of days, since months are not all the same length: with the 1st and 1 month,
the invoice raised on 1 February covers everything due up to 31 March.

### Renewal notice

Set **Renewal notice day** (1–28, with a consolidated billing day) to email
each customer, on that day of the month, the list of what the next billing day
will invoice them for: each service, addon and domain with its renewal date
and amount, and the total with the tax the invoice will add. The customer has
until the day before the billing day to cancel a service or switch a domain's
automatic renewal off; what they keep needs nothing from them. The list comes
from the same query the billing run uses, so it is what they are invoiced for,
less what they cancel in between.

The notice goes out once a month (`pnlcs:renewal-notice`, daily, at 09:30 by
default, does nothing on other days).
`php artisan pnlcs:renewal-notice --dry-run` prints
what it would send, on any day. The wording is the **Renewal Notice** email
template, with `{billing_date}`, `{cancel_by}`, `{account_name}` and
`{renewal_list}`.

## Payment reminders

As the due date approaches and passes, the customer receives **reminder
emails** on a schedule you control. This nudges them to pay before anything is
interrupted.

## Overdue → Suspend → Terminate

If a renewal invoice isn't paid:

1. **Overdue** — past the due date, the invoice is marked overdue and reminders continue.
2. **Auto-suspend** — after a grace period you configure, the service is
   **suspended** on the server (the site goes offline, the account still exists).
3. **Auto-terminate** — after a further period, the service can be
   **terminated** (the account is deleted).

Paying the outstanding invoice at any point **automatically unsuspends** the
service — once nothing is still owed on it. A bank-transfer notice moves the
invoice to *payment pending* before any money has arrived, and that is not a
payment: the service stays suspended until the amount is in.

**A product may keep its own periods.** **Products → edit → Automation** has a
*suspend after* and a *terminate after* in days; left empty, the general
settings under **Setup → Automation** apply, as they always have. A product
that sets *terminate after* is terminated on its own schedule even while the
general termination switch is off — filling the field in is the opt-in.

**A suspended service is shown, not worked on.** The customer can still open
it and download what is theirs, but the panel login, the module buttons and
the hosting tabs are refused while it is suspended: suspension stopped
billing's argument, not the panel.

## Late fees

You can add a **late fee** to invoices that pass their due date — a fixed
amount or a percentage.

## Auto-renew

Services and domains can **auto-renew**: PNLCS creates the renewal invoice and,
where a stored payment method exists, attempts payment automatically.

**Cancelling a renewal invoice** does not stop the renewal: the next nightly run
raises it again. That is what you want when the invoice was wrong and you expect
a corrected one. When it should not come back, choose **Cancel, Do Not Raise
Again** instead, on the invoice or as a bulk action. Over the API, send
`stop_rebill` with `status=cancelled` to `updateinvoice`.

The service, addon or domain then keeps its due date, and **nothing is invoiced
for it while that date stands**. The cancelled invoice says so. Once the date
moves on, because a renewal is paid or staff change it, the next invoice is
raised as usual. To bill the item without waiting for that, create an invoice
for the client and choose it there; the client can also use **Renew now**.

To stop billing a service for good, switch its auto-renew off or cancel the
service.

## Refunds

You can **refund** a paid invoice — fully or partially — through the original
gateway or offline for bank transfers. Once everything paid on it has been
refunded, the invoice moves to *Refunded*; after a partial refund a paid
invoice stays *Paid* (and a *Partially Paid* one stays *Partially Paid*). The
money is returned via the gateway.

## What runs when

| Task | Typical schedule |
|------|------------------|
| Generate renewal invoices | Daily |
| Mark overdue invoices | Daily |
| Payment reminders | Daily |
| Apply late fees | Daily |
| Auto-suspend unpaid services | Daily |
| Unsuspend on payment | Every 30 minutes |
| Currency rate update | Daily |
| Database backup | Daily |
| Retry failed provisioning | Every 5 minutes |
| Import support mailboxes | Every 5 minutes |

Full list and command names: [Scheduled Commands](../reference/scheduled-commands.md).

## You're always in control

Every automated action can also be done **manually** from the admin panel —
create an invoice, mark it paid, suspend a service, issue a refund, accept an
order. Automation just handles the routine so you don't have to.
