# Scheduled Commands

Everything PNLCS does by itself runs from Laravel's scheduler, driven by
**one** cron line for the web server user:

```
* * * * * cd /var/www/pnlcs && php artisan schedule:run >> /dev/null 2>&1
```

The Docker image runs the scheduler inside the container; there is no cron
line to add there.

## What runs, and when

Times are in the application time zone, UTC unless `config/app.php` has been
changed.

### Billing

The daily billing chain starts at **Setup → General Settings → Invoicing →
Daily billing run starts at**, 06:00 unless changed. The rows marked
`start ±N`, here and in the tables below, move with that setting, each keeping
its distance from the start in minutes; the clock times shown are the defaults.

A change applies from the scheduler's next minute. A start later today runs the
chain today, also when it has already run; nothing is invoiced, charged or sent
twice. A start that has passed today runs from tomorrow on.

A start from 22:30 to 23:14 is refused. It would put midnight between the card
charge and the suspension or the late fee, which go by calendar date and would
then come before that day's charge. A start in the last two hours is refused as
well: the chain would begin in the middle, without the charge.

| Command | When | What it does |
|---|---|---|
| `pnlcs:included-domains` | daily 05:50 (start -10) | Renews at the registrar the domains a product renews free (14 days before they are due), and gives a domain its list price back once its service no longer qualifies |
| `pnlcs:generate-invoices` | daily 06:00 (the start) | Raises renewal invoices for services, addons and domains coming due |
| `pnlcs:mark-overdue` | daily 06:30 (start +30) | Marks unpaid invoices past their due date as overdue |
| `pnlcs:auto-charge` | daily 06:45 (start +45) | Charges stored cards for due invoices; does nothing until **Automatic Payment** is switched on (**Setup → General Settings**) |
| `pnlcs:auto-charge --rescue` | every 15 minutes | Finishes card charges a crashed run left halfway; does nothing while automatic payment is off |
| `pnlcs:apply-late-fees` | daily 07:30 (start +90) | Adds late fees to overdue invoices, if late fees are set up |
| `pnlcs:payment-reminders` | daily 08:00 (start +120) | Emails reminders for invoices coming due and overdue |
| `pnlcs:renewal-notice` | daily 09:30 (start +210) | On the **renewal notice day**, emails each customer what the next billing day will invoice; does nothing on other days, or without a consolidated billing day (**Setup → General Settings**). `--dry-run` lists it on any day |
| `pnlcs:unsuspend-on-payment` | every 30 minutes | Unsuspends services whose invoice has been paid |
| `pnlcs:cc-expiry-alerts` | monthly | Tells customers whose stored card is about to expire |
| `pnlcs:detach-payment-methods` | every 5 minutes | Asks the gateway to forget cards customers removed |
| `pnlcs:currency-update` | daily 05:30 (start -30) | Updates exchange rates (setting `currency_auto_update`; `--force` runs it anyway) |
| `pnlcs:tax-rates-update` | daily 05:20 (start -40) | Writes the standard VAT rate of each EU country on its default tax rule, from the European Commission's database (setting `TaxRatesAutoUpdate`, off by default; `--dry-run` shows the differences, `--force` runs it anyway). The shop's own country is reported, never changed |

### Services

| Command | When | What it does |
|---|---|---|
| `pnlcs:auto-suspend` | daily 07:00 (start +60) | Suspends services whose invoices stayed unpaid past the grace period |
| `pnlcs:auto-terminate` | daily 08:00 (start +120) | Terminates long-suspended services; does nothing until **auto-termination** is switched on (**Setup → General Settings → Automation**). A product with **notice days** has its customer emailed the date the service ends that many days ahead, and the service is not terminated before that date |
| `pnlcs:process-cancellations` | daily 02:00 | Carries out cancellation requests that are due |
| `pnlcs:module-queue` | every 5 minutes | Retries server actions that failed, with increasing delays |
| `pnlcs:usage-polling` | hourly | Reads disk and bandwidth use from the servers, for overage billing |

### Domains and SSL

| Command | When | What it does |
|---|---|---|
| `pnlcs:domain-sync` | 03:00–06:00 every 15 min | Reads expiry, status and nameservers from the registrars; batches domains, oldest first |
| `pnlcs:domain-renewal-reminders` | daily 09:15 | Emails customers whose domains are about to expire; does nothing while **domain renewal reminders** are switched off (**Setup → General Settings → Domains**) |
| `pnlcs:registrar-balance` | 08:00 and 20:00 | Warns when the prepaid balance at the watched registrar falls to the floor |
| `pnlcs:ssl-status-poll` | every 5 minutes | Checks pending certificate orders with the SSL provider |
| `pnlcs:ssl-expiry-check` | daily 09:00 | Warns about certificates about to expire |

### Support and upkeep

| Command | When | What it does |
|---|---|---|
| `pnlcs:mail-import` | every 5 minutes | Turns email in support mailboxes into tickets |
| `pnlcs:ticket-escalation` | every 15 minutes | Applies your ticket escalation rules |
| `pnlcs:db-backup` | daily 04:30 (start -90) | Backs up the database ([Backups](../install/backups.md)) |
| `pnlcs:prune-logs` | daily 03:45 | Deletes old rows from log and history tables (`retention_*_days` settings) |
| `pnlcs:update-check` | daily 05:10 | Looks for a newer PNLCS release on the chosen channel and says so; installs nothing ([Updating](../install/updating.md)) |
| `pnlcs:update --from-request` | every minute | Runs the check or update an administrator asked for on **Setup → Updates**; does nothing otherwise |
| `pnlcs:update-rollback --abandoned` | every minute, even in maintenance | Self-healing: rolls back an update whose process died part way and brings up a finished one left in maintenance; does nothing otherwise ([Updating](../install/updating.md)) |
| `queue:work` | every minute | Sends queued mail and runs queued jobs, then stops |

## The queue

With `QUEUE_CONNECTION=sync` (the default), mail and jobs run immediately and
the `queue:work` line has nothing to do. With `QUEUE_CONNECTION=database`, the
scheduler's `queue:work` sends queued work within a minute: no separate worker
is needed. Run a permanent worker only if you want queued jobs to go out
instantly; see [installation step 14](../install/native.md#14-queue-no-separate-worker-needed).

## Running a command by hand

From the PNLCS directory, as the web server user:

```bash
php artisan pnlcs:db-backup
php artisan pnlcs:currency-update --force
php artisan pnlcs:prune-logs --dry-run
php artisan schedule:list          # everything scheduled, with the next run time
```

One command is not scheduled at all and is meant to be run once, after an
upgrade:

```bash
php artisan pnlcs:translate-invoice-cycles --dry-run   # report, change nothing
php artisan pnlcs:translate-invoice-cycles
```

New invoice lines name the billing cycle in the customer's language. Lines
written before that carry the English word ("Hosting (monthly)"); this
rewrites them in the language of the document. It touches **open** invoices
only — unpaid, overdue and draft — because a settled document's text is part
of the record.

Older domain lines use English wording too ("Domain Registration: ... — 1
Year(s)"). Translate those labels and year counts with:

```bash
php artisan pnlcs:translate-domain-lines --dry-run   # report, change nothing
php artisan pnlcs:translate-domain-lines             # open invoices only
php artisan pnlcs:translate-domain-lines --include-paid
```

The command changes only the label and the year count. Domain, period, amounts
and invoice numbers stay as they were. `--include-paid` is deliberately
explicit because a paid invoice is a historical document.

An addon follows its service's renewal date. Changing the service date from
the admin screen now moves its addons with it; older rows may still disagree.
Repair them with:

```bash
php artisan pnlcs:sync-addon-due-dates --dry-run
php artisan pnlcs:sync-addon-due-dates
```

It updates active, pending and draft addons and leaves cancelled or terminated
ones alone. Amounts, invoices and first-invoice dates are untouched.

**Utilities → Automation Status** in the admin area shows when the scheduled
jobs last ran.
