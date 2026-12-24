# Service Expiry Notice

A service that renews is announced by its invoice. One that does not renew
has no invoice, and it used to stop with nobody told: the customer found out
when the site, the mailbox or the backup no longer answered. With this notice
on, PNLCS emails the customer some days before a service ends without
renewing.

It is off by default. Turn it on under **Setup → General Settings →
Automation → Tell customers a service is ending, days before**, with the days
separated by commas: `15, 7, 1` sends one email fifteen days before the end,
one a week before and one the day before. Leave the field empty to switch the
notice off.

## Which services are told

Active services that end on a known day and are not renewed:

| Case | The day it ends | What the email says |
|---|---|---|
| Automatic renewal is switched off, on a recurring product | The next due date | It is not invoiced again; switch renewal back on from the service page to keep it |
| The customer asked to cancel at the end of the billing period | The next due date | They asked for it; contact us if they changed their mind |
| The server module reports an end date of its own, for example a trial | The date the module gives | It was set up for a fixed time; contact us to keep it |

A service that renews automatically is never told: its renewal invoice says
what is needed. Free and one-time products are told only when their module
reports an end date, since their due date is not an end. Suspended, cancelled
and terminated services are not told, and neither is a service with a
cancellation that takes effect immediately.

## When it is sent

`pnlcs:service-expiry-notices` runs once a day (08:45).

- Each notice is sent **once** for an end date. If the end date moves, for
  example renewal is switched back on and off again a year later, the new
  date is told again.
- If the scheduler missed some days, only the notice nearest to the end is
  sent, not one email for each day missed.
- A service that starts ending with less time left than the first notice
  gets its first email at the next run: renewal switched off ten days before
  the due date, with `15, 7, 1`, is told the next morning, then a week before
  and the day before.
- Nothing is sent on the last day itself.
- Once renewal is switched back on, or the cancellation is withdrawn, the
  remaining notices are not sent.

To see what a run would send without sending or storing anything:

```bash
php artisan pnlcs:service-expiry-notices --dry-run
```

## The email

The text is the **Service Expiry Notice** email template (**Setup → Email
Templates**), so you can reword it or switch it off. Its merge fields are
`{client_name}`, `{product_name}`, `{service_domain}`, `{service_end_date}`,
`{days_remaining}`, `{expiry_reason}` (why the service ends and what to do to
keep it, in the customer's language) and `{CompanyName}`.

## Modules with an end date of their own

A server module joins by implementing `App\Contracts\ServiceExpiryProvider`:
one method, `serviceExpiresOn(Service)`, returning the last day of the
service, or `null` when it has none. A date from the module comes before the
billing dates.
