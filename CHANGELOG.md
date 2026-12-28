# Changelog

All notable changes to PNLCS are documented here. Newest first.

## 1.41.0 — 2026-12-29

Refunds made in a payment gateway's own dashboard are booked as they happened,
three reports are corrected, and Bulgarian is complete. This release is mostly
corrections.

### Read this before you update

The update keeps your settings and your data; the one thing it deletes is in
point 5. Nothing new is switched on. If none of these points is about your
shop, there is nothing to do.

1. **If you charge a payment fee and refund from the gateway's own dashboard**
   (Stripe, PayPal, Mollie, Razorpay), look at those invoices. When the whole
   payment went back, fee included, PNLCS did not record the refund and the
   invoice stayed *Paid*. It is now recorded in full. The update does not
   correct earlier ones: open the invoice and record the refund there with
   *Refund via gateway* unticked, which books it without the fee. A gateway
   set to refund its fee was not affected.
2. **If you refund at the gateway and also record it in PNLCS by hand**, the
   refund was booked a second time when the gateway reported it. It is now
   booked once; refunds that already stand there twice stay as they are. The
   two are matched by payment and amount. So if you return money another way
   and later refund exactly the same amount of the same payment at the
   gateway, record the later one by hand.
3. **If you issue a credit note on refund** (Setup → General Settings, off by
   default), Reports → Income by Product and Sales Tax Liability show other
   figures, for past months too. A sale refunded in full was taken off twice:
   a sale of 100 came out as -100. The sale now counts in the month it was
   paid and the refund in the month it was made. If you filed tax from Sales
   Tax Liability, compare those months.
4. **Reports → Aging Invoices names two groups differently.** Invoices not due
   yet, or due today, are now "Not yet due", and "0-30 days" is "1-30 days",
   in the CSV export as well. Change the name in a spreadsheet or script that
   reads it.
5. **Ticket replies you removed lose their original email.** Removing a reply
   emptied its text but kept the email it came from in the database. The
   update deletes what is left of replies already removed. This cannot be
   undone. Every other reply keeps its original email.
6. **If you use KSeF and your first import failed part of the way**, purchase
   invoices from earlier in the year may be missing: the next import fetched
   only recent ones. Sales and purchases now each continue from where they
   stopped. If an import has completed since, it does not go back by itself,
   so compare the purchase invoices in PNLCS with KSeF once.

The Docker image is still `panelica/pnlcs-runtime:1.5`.

No beta came before this release. In a test before publishing, two identical
shops, one on 1.40.0 and one on this version, ran the same 35 days of billing:
the same 35 invoices and the same 129 emails came out.

Thank you [@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#768 to #773),
[@hedon77](https://github.com/hedon77) (#758 to #764),
[@dnshouse](https://github.com/dnshouse) (#774 to #776) and
[@davidcelekli](https://github.com/davidcelekli) (#757, #767).

### Added

- **Bulgarian is complete** (#776): the 107 texts that came with 1.40.0, and
  six that were still in English.

### Changed

- **The settings of every payment gateway PNLCS ships come from the form its
  module declares** (#758 to #764), as Stripe's do since 1.40.0: Authorize.Net,
  bank transfer, iyzico, Mollie, PayPal, Razorpay and Tpay. The screen looks
  the same and what you saved stays as it is.

### Fixed

- **A refund of a whole payment that carried a fee**, made at the gateway, is
  recorded, fee included (#768).
- **A refund recorded by hand is not booked again** when the gateway reports
  it (#769).
- **A refund with a credit note is taken off Income by Product and Sales Tax
  Liability once** (#757).
- **Aging Invoices** no longer lists invoices that are not due yet as up to 30
  days late (#767).
- **No payment reminder on the day a draft invoice is issued** (#770). A draft
  created days earlier got one together with the invoice email.
- **A reply split into a new ticket keeps its original email and its edit
  history** (#772).
- **Removing a ticket reply removes its original email too** (#773).
- **A KSeF import that failed between sales and purchases** fetches the
  purchases from where they stopped (#771).
- **The tools that build the styles and scripts are updated** (#775). `npm
  audit` listed nine advisories in them and now lists none. None of these tools
  is part of what an installation runs.

### Database changes

Two migrations, both safe to run twice. They took under a second together on a
small shop.

- `tickets.original_message`, empty for every existing ticket (#772). Adding
  the column can take longer on a very large `tickets` table.
- The original email of ticket replies already removed is deleted (#773).
  Rolling the migration back does not bring it back.

### For theme and module authors

- A report that extends `App\Reports\AbstractReport` can call
  `wherePaidOrCredited()` to count paid invoices together with their credit
  notes (#757).
- All gateways PNLCS ships now declare `configSchema('gateway')` and can serve
  as examples. `getConfigFields()` still works for yours.
- A theme copy of the page below keeps working. It shows the original email of
  a split-off message once you add
  `@include('admin.tickets.original-email', ['original' => $ticket->original_message])`.

### Views a theme may override that changed

- `admin/tickets/original-email.blade.php` (new)
- `admin/tickets/show.blade.php`

## 1.40.0 — 2026-12-25

One VAT invoice per payment however often it is confirmed, a dark theme and a
faster ticket desk for staff, a start time for the daily billing run, and
French and Brazilian Portuguese.

### Read this before you update

The update keeps your settings and your data. Point 1 needs something from
you if you use KSeF; points 2 to 5 are changes you will notice. If none of
them is about your shop, there is nothing to do.

1. **If you use KSeF (Polish e-invoicing)**, each environment - integration,
   demo, production - now has a certificate and private key of its own. What
   you saved before stays in use until you fill in a field of the environment
   you work in. From then on only that environment's own fields count, so
   enter the certificate, its private key and, if the key has one, its
   passphrase together. With the certificate alone KSeF counts as not
   configured.
2. **Emails to some customers change language.** A customer whose language is
   switched off in your shop was still emailed in it, and one with no language
   set was emailed in English. Both now get your shop's default language, the
   one the site shows them. Everybody else's emails stay as they are.
3. **More replies land in the right ticket.** A customer's reply whose subject
   lost the ticket number opened a new ticket. It is now added to the ticket
   whose email it answers, while that ticket is open. New-ticket emails to
   the staff of a department no longer go in copy to the customer's contacts;
   the company address keeps its copies as they were.
4. **French and Brazilian Portuguese are translated.** Both showed English
   until now. If one of them is switched on in your shop, your customers see
   it translated after the update. Much of the text is machine translated; you
   can change any of it under Setup → Languages.
5. **Two reports show other figures.** Reports → Customer Retention now shows
   the customers and the revenue lost in each month. The old rate stayed near
   100% however many left. Server Revenue Forecast shows less where a price
   covers a term such as ten months, which it counted as one month.

Everything else that could change how your shop works is off until you turn it
on: the end-of-service notice, files and department addresses in ticket
emails, emails to staff about client replies, the contact form's minimum time,
the first invoice number and the dark theme. The billing run still starts at
06:00. The Docker image is still `panelica/pnlcs-runtime:1.5`.

No beta came before this release. In a test before publishing, two identical
shops, one on 1.39.0 and one on this version, ran the same 35 days of billing:
the same 37 invoices and the same 134 emails came out.

Thank you [@redlotusaustin](https://github.com/redlotusaustin) (#693 to #707,
#723), [@dnshouse](https://github.com/dnshouse) (#738, #741, #744, #747 to
#750), [@hedon77](https://github.com/hedon77) (#724, #754),
[@vvezzola](https://github.com/vvezzola) (#727, #753),
[@davidcelekli](https://github.com/davidcelekli) (#745, #746),
[@Jeimerson](https://github.com/Jeimerson) (#751) and
[@somosdigital-net](https://github.com/somosdigital-net) (#732).

### Added

**Billing and products**

- **The daily billing run starts when you say** (#703): Setup → General
  Settings → Invoicing. Overdue marks, card charges, suspension, late fees and
  reminders follow in the same order and at the same distance as before; the
  database backup and the exchange rates move with it.
- **Cancel a renewal invoice for good** (#705). "Cancel, Do Not Raise Again"
  stands beside the ordinary button, which still lets the next run raise the
  renewal again. The API takes `stop_rebill`.
- **A first number for invoices and proformas** (#741), for a series continued
  from another system.
- **Products priced by their options** (#727). With the box ticked on the
  product, it may cost 0 by itself and the chosen options make the price.
- **A notice before a service ends without renewing** (#753). Enter the days,
  such as `15, 7, 1`, under Setup → General Settings → Automation
  ([guide](https://github.com/Panelica/pnlcs/blob/v1.40.0/docs/guides/service-expiry-notice.md)).
- **The recurring total with add-ons** on the service page, for staff and for
  the customer (#704).

**Tickets and email**

- **On the ticket list** (#693): an "Assigned to me" filter, an auto-refresh
  and a button that closes the ticked tickets without emailing anybody.
- **Newest reply first** (#694), for each member of staff under My Account and
  for customers on the ticket page.
- **Files from a staff reply go with the email** (#695), up to the size you
  set. **Staff can be told about client replies** in their departments, each
  on their own staff form.
- **Ticket email from the department's address** (#696), a switch on each
  department, and sender fields on every email template. Check SPF and DKIM of
  the address first.
- **A minimum time on the contact form** (#698): a message sent back faster
  than a person can type is dropped. Setup → General Settings → Security.

**Staff area**

- **A dark theme** (#700). Each member of staff turns it on under their name in
  the top bar; it is remembered per browser.
- **Link a server account to a service you already bill** (#707), instead of
  importing it as a second one.
- **Customer Retention** shows customer and revenue churn for this month and
  the twelve before it (#746).
- **KSeF** (#724): imported invoices are grouped by month and show their
  lines, an import shows its progress and goes on after a rate limit.

**Languages**

- French and Brazilian Portuguese (#751), and most of what was missing in
  Spanish (#751) and Bulgarian (#744). About 60 texts new in this release are
  still in English in the first three, about 110 in Bulgarian.

### Changed

- **The lists of clients, domains, services, orders, invoices and tickets
  filter by status with the same tabs** (#699). Clients and domains had a
  drop-down.
- **Staff forms that list your clients** use one order, active first, and one
  label (#701). Create Ticket suggests clients as you type.
- **The figures on a client's page open the tab they count** (#702).
- **Module pages list what is switched on first** (#750).
- **Stripe's settings come from the form the module declares** (#754). What
  you saved stays as it is.

### Fixed

- **A paid proforma could get two VAT invoices** (#747) when its payment was
  confirmed twice at the same moment, and two proformas could get the same
  invoice number. One invoice is issued now, and each has its own number.
- **An order's first invoice lists the product before its addons** (#732).
- **The service page failed with error 500** when a module named a usage figure
  after a language file (#749).
- **A setting the browser refuses opens its tab.** Saving General Settings did
  nothing, without a message, when the wrong value was on another tab.
- **The window for a ticket department scrolls**, so its save button is in
  reach on a small screen.

### Database changes

Seven migrations, all additive and safe to run twice. They took under a second
together on a small shop. Five of them add columns to existing tables, which
can take longer on a very large one.

- `admins.preferences` (#694, #695) and `invoices.rebill_renewals`, which is on
  for every existing invoice, so they behave as before (#705);
- `environment` and `last_activity_at` on the KSeF import tables; existing rows
  get the environment you had chosen (#724);
- `ticket_departments.send_from_address`, off (#696);
- the table `service_expiry_notices` and the email template "Service Expiry
  Notice" in every installed language (#753).

### For theme and module authors

- **An addon can have a section in the admin sidebar** (#723): `sidebar` on its
  `adminMenu()` entry, with `icon`, `children` and a `badge` on a child
  ([modules guide](https://github.com/Panelica/pnlcs/blob/v1.40.0/docs/developer/modules.md)).
- A server module can name the domains that carry mail with `mailDomains()` and
  `mailDomainsNotice()` (part of #706).
- A server module that knows when a service ends implements
  `App\Contracts\ServiceExpiryProvider` (#753).
- A report may return `summary` and `notes` beside its table (#746).
- A gateway can declare its settings with `configSchema('gateway')`, as Stripe
  does (#754). `getConfigFields()` still works.
- A theme with its own contact page: add
  `@include('client.partials.form-spam-guard')` inside the form before you set
  a minimum time. Without it every message from that page is dropped.
- Theme copies of the pages below keep working. They do not show what is new
  on them until you add it.

### Views a theme may override that changed

- `admin/auth/login.blade.php`
- `admin/auth/two-factor.blade.php`
- `admin/bulk/mass-email.blade.php`
- `admin/clients/index.blade.php`
- `admin/clients/show.blade.php`
- `admin/config/addon-modules.blade.php`
- `admin/config/addon-output.blade.php`
- `admin/config/admins.blade.php`
- `admin/config/billable-items.blade.php`
- `admin/config/client-groups.blade.php`
- `admin/config/email-templates.blade.php`
- `admin/config/gateways.blade.php`
- `admin/config/modules.blade.php`
- `admin/config/registrars.blade.php`
- `admin/config/server-sync.blade.php`
- `admin/config/ssl-modules.blade.php`
- `admin/config/ticket-departments.blade.php`
- `admin/config/ticket-statuses.blade.php`
- `admin/domains/index.blade.php`
- `admin/invoices/create.blade.php`
- `admin/invoices/index.blade.php`
- `admin/invoices/show.blade.php`
- `admin/ksef/imported-show.blade.php`
- `admin/ksef/index.blade.php`
- `admin/layouts/app.blade.php`
- `admin/orders/index.blade.php`
- `admin/products/create.blade.php`
- `admin/products/edit.blade.php`
- `admin/projects/create.blade.php`
- `admin/quotes/create.blade.php`
- `admin/reports/show.blade.php`
- `admin/services/index.blade.php`
- `admin/services/show.blade.php`
- `admin/settings/appearance.blade.php`
- `admin/settings/general.blade.php`
- `admin/settings/my-account.blade.php`
- `admin/tickets/create.blade.php`
- `admin/tickets/index.blade.php`
- `admin/tickets/show.blade.php`
- `client/cart/configure.blade.php`
- `client/cart/store.blade.php`
- `client/contact.blade.php`
- `client/services/hosting/email.blade.php`
- `client/services/show.blade.php`
- `client/tickets/show.blade.php`
- `emails/ticket-reply.blade.php`
- `sections/hosting-plans.blade.php`
- `sections/vps-plans.blade.php`

## 1.39.0 — 2026-12-23

Eighteen reviewed pull requests: a correct income forecast, a warning for
mailboxes that are nearly full, Bulgarian, and fixes to things customers see.

### Read this before you update

The update keeps your settings and your data. Point 1 needs something from
you; points 2 to 4 are changes you will notice. If none of them is about your
shop, there is nothing to do.

1. **If you translate with your own OpenAI key, choose a new model** under
   Setup → Languages. OpenAI switched off `gpt-5` and `gpt-5-mini` on
   11 December 2026, and switches off `gpt-4o`, `gpt-4o-mini`, `gpt-4.1` and
   `gpt-4.1-mini` on 14 January 2027
   ([OpenAI's list](https://developers.openai.com/api/docs/deprecations)).
   The update does not change the model you saved, and once that model is gone
   a translation run stops with an error. What is already translated stays.
2. **If your invoice numbers begin with the counter**, such as `1/2026` from
   `{num:1}/{year}`, the next invoice now gets the highest number issued plus
   one. Before, it could jump ahead. With the year in the format the counter
   starts again at 1 every January, with the month every month, even if "Reset
   numbering each year" is off. Proforma numbers work the same way. A format
   with something in front of `{num}`, like the default
   `INV-{year}{month}-{num}`, and `{num}` on its own count as before. Setup →
   General Settings → Invoicing shows the next number as "Preview".
3. **Reports → Income Forecast shows higher figures.** A monthly service was
   counted once in a year it renews twelve times. The new figures are the
   correct ones; no new business came in.
4. **The default registrar moved** from Setup → Domain Registrars to Setup →
   General Settings → Domains. Your choice is kept. To change it, staff now
   need the permission "manage settings"; "manage registrars" was enough
   before.

The mailbox warning, Bulgarian and `DB_ENGINE` are off until you turn them on.
The Docker image is still `panelica/pnlcs-runtime:1.5`.

No beta came before this release. In a test before publishing, two identical
shops, one on 1.38.0 and one on this version, ran the same 35 days of billing:
the same invoices and the same 134 emails came out.

Thank you [@hedon77](https://github.com/hedon77) (#713 to #720, #722),
[@dnshouse](https://github.com/dnshouse) (#737, #739, #740, #742, #743),
[@vvezzola](https://github.com/vvezzola) (#712, #731),
[@samarthputhraya](https://github.com/samarthputhraya) (#730, #735) and
[@davidcelekli](https://github.com/davidcelekli) (#726).

### Added

- **A warning for mailboxes that are nearly full** (#731). Once a day PNLCS
  reads how full the mailboxes of each active service are, and emails the
  customer once when one crosses the share of its limit you choose, 70 to 95
  percent. Off by default: Setup → General Settings → Automation. Plesk is the
  first module that reports mailboxes; the contributor checked it against Plesk
  Obsidian on Linux and Windows, our own tests use simulated answers. Once it
  is on, `php artisan pnlcs:mailbox-usage --dry-run` lists what the daily run
  would send, without sending it.
- **Bulgarian** (#737), with its own email templates. About 4 percent of the
  texts, most of them in the admin area, still show in English. Like every
  language, it arrives switched off.
- **`DB_ENGINE`** (#740), for MySQL and MariaDB servers that create MyISAM
  tables by default. Installing on one stopped with error 1071,
  `Specified key was too long`; with `DB_ENGINE=InnoDB` in `.env` it goes
  through. Not set, nothing changes.
- **An addon can hide hosting tools of a service** (#742), with the
  `ServiceHostingFeatures` hook. The service page, the dashboard, the tool
  pages and the welcome mail all follow it.

### Changed

- **Registrar settings render from the form each module declares**: Namecheap
  (#714), OpenProvider (#715), eNom (#716), ResellerClub (#717), DomainNameAPI
  (#718) and Manual (#719), after HRD and OVH. GoGetSSL does the same for SSL
  (#722). Saved settings stay as they are. A save now checks that the fields
  the module cannot work without are filled in; a registrar can always be
  switched off, complete or not.
- **The default registrar moved** to Setup → General Settings → Domains, with
  the other domain settings, and saving General Settings returns to the tab
  you were on (#720).
- **New models for machine translation** (#735, asked for in #730):
  `gpt-6-luna`, `gpt-6.1-terra` and `gpt-6.2-sol`. OpenAI is shutting down all
  six that were offered before. A model you saved is kept; a shop that never
  chose one moves to `gpt-6-luna`.

### Fixed

- **The income forecast** (#726) counted a monthly service once in a year it
  renews twelve times, and left out a service due today. A service that will
  not be invoiced again - renewal off, a cancellation waiting, a one-time
  price - still shows once, at its due date.
- **Invoice numbers that begin with `{num}`** (#712), such as
  `{num:1}/{year}`. The next number was the highest row id plus one, so the
  series skipped numbers, and drafts issued one after the other were given the
  same one. It now continues from the highest number issued in the series.
- **The cart showed each message twice** (#739). In the same change: links in a
  stored email open in a new tab, a long domain name wraps in the search
  results, and a saved card reads "Card" instead of a translation key.
- **A new language keeps the email templates you switched off** switched off
  (#737). They were all on in the new language.
- **A yes/no setting** in a registrar's declared form is drawn as yes/no, not
  as a text field (#713).
- **A module you added** is listed under the name its manifest gives (#743).

### Database changes

Three migrations, all additive and safe to run twice. None rewrites an
existing table, so they take seconds on a shop of any size:

- the Bulgarian row in `languages`, switched off, with its email templates
  (#737);
- the table `service_mailboxes`, empty until the warning is turned on (#731);
- the email template "Mailbox Usage Warning" in every installed language
  (#731).

### For theme and module authors

- A server module that implements `App\Contracts\MailboxUsageProvider` - one
  method, `mailboxUsage(Service)` - joins the mailbox warning
  ([guide](https://github.com/Panelica/pnlcs/blob/v1.39.0/docs/guides/mailbox-usage-warning.md)).
- `ServiceHostingFeatures` receives `service` and `features`. Return an array
  of keys to keep only those; return nothing to leave the list alone.
- `InvoicePdfService::filename($invoice, $prefix)` names the PDF for the
  download and for every mail that attaches it (#742). An addon that swaps the
  PDF service can override it.
- An SSL module can declare its form with `configSchema('ssl')`.
  `getConfigFields()` is still the fallback.
- `display_name` in `pnlcs.json` is what the forms call a server or SSL
  module (#743).
- A theme with its own copy of `admin/config/registrars.blade.php` from before
  this release keeps working: the address its default-registrar form posts to
  is still there, and now needs the permission to manage settings.
- A theme with its own copy of `admin/settings/general.blade.php` keeps working
  too, and saving it leaves the default registrar alone. The default registrar
  and the mailbox warning are not on it until you add the two fields.

### Views a theme may override that changed

- `admin/config/registrars.blade.php`
- `admin/config/ssl-modules.blade.php`
- `admin/settings/general.blade.php`
- `client/cart/index.blade.php`
- `client/domain-search.blade.php`
- `client/emails/show.blade.php`

## 1.38.0 — 2026-12-15

Fifty-one reviewed pull requests. Three threads run through it. The module
platform finished the job it was started for: every panel module PNLCS ships
now declares its usage and its server form on one manifest, and registrars
declare their configuration the same way. Money gained the operations a
business actually asks for - merging a customer's open invoices, bringing
invoice history over from WHMCS, recording a refund made at the gateway - and
lost a handful of ways to bill the same thing twice. And a long tail of
things that were simply wrong got fixed, most of them reported by people
running it: a welcome mail pointing customers at the WHM port, a client list
whose name column did not sort, an export button that exported nothing, a
ticket reply arriving with the whole conversation quoted under it.

### Added

- **Merge a customer's open invoices into one** (#674). Select them in the
  admin invoice list; the lines, orders and billable items move to the oldest,
  the others are cancelled and their trail says where their lines went. It
  refuses rather than guesses: an invoice that already carries money, a charge
  in flight, a reported payment, one already sent to KSeF, mixed currency,
  rate or tax, and a selection mixing new orders with renewals are each named
  in the refusal.
- **Invoice history from WHMCS** (#675). Paid, cancelled and refunded invoices
  come over with their own numbers and amounts, created directly so nothing is
  announced - no mail, no hook, no order accepted, no renewal, no commission -
  and found again by their WHMCS id so a second run adds only what the first
  did not. Open invoices are deliberately left behind: here they would be
  reminded and suspended for while WHMCS still holds them.
- **Refunds and lost disputes made at the gateway are recorded** (#641).
  Stripe, PayPal, Mollie and Razorpay webhooks book them once per gateway
  refund id, through the same path an admin refund takes, so the invoice
  status, the affiliate reversal and the credit note all follow. An opened
  dispute notifies staff; the books change when one is lost. Refunds are
  serialised per invoice, so an admin refund and the gateway's webhook cannot
  book the same money twice.
- **Score an order placed from a Tor exit** (#678), as a score of its own
  under the worst-signal rule, never added to the others. Zero by default,
  which is off.
- **A margin and a price-sync switch per domain extension** (#710). A null
  margin means the registrar's, as before, and the switch lets an operator
  keep their own prices for one extension while the registrar still registers
  the name.
- **A staff note on a domain** (#671). The field existed in the database and
  on the page with nothing able to write it.
- **Configurable first payment reminder** (#708): seven, three or one day
  before the due date, or only after it. Seven as before.
- **Output hooks on the invoice pages** (#660) - `ClientAreaInvoiceDetailsOutput`
  and `AdminInvoicesControlsOutput` - and `EmailPreSend` now says which mail it
  is and what it is about (#659), so an addon can act on one kind of mail or
  add the files that belong to one invoice.
- **A certificate check per server** (#676) for cPanel, Plesk, DirectAdmin,
  HestiaCP and aaPanel. Off unless the server record asks for it, so every
  existing installation keeps calling its panel exactly as it does today.
- The admin WHOIS tool asks the servers the availability search asks, and
  falls back to RDAP for the registries that answer no port 43 at all (#677).

### Changed

- **Every shipped panel module reports usage through the platform** - Panelica
  (#642), aaPanel (#644), Vultr (#645), Proxmox (#647) and DirectAdmin (#640),
  after HestiaCP, cPanel and Plesk. The live response keeps its `disk`,
  `bandwidth`, `counts`, `cpu` and `ram` keys, derived from the declared
  metrics, so pages and clients that read them keep working. One reading of a
  cPanel server's accounts now answers for a minute instead of per page view
  (#669).
- **Registrar configuration renders from the module's declared schema** (#673),
  with HRD and OVH declaring theirs (#711) and the legacy fields as the
  fallback, so a registrar that declares nothing is unchanged.
- **A quote's invoice falls due on the shop's terms** or the customer's, like
  every other invoice (#662). It was a fixed thirty days.
- **Accepting an order by hand queues the setup** instead of waiting for it in
  the request (#683), which timed out while the server was still building the
  account. The order page says the setup is running and reloads until it is
  done.
- Usage is rounded to the nearest whole number rather than cut off (#665), so
  a module reporting 99.6 % is shown at 100 and 0.6 is no longer nothing.
- The months-ahead billing setting accepts what its form offers, three, rather
  than twelve (#664).
- The email-verification hint says that an unproven address is stopped before
  opening a ticket as well as at the checkout (#663), which is what the gate
  has done since 1.37.
- The legacy `ModuleOptionSourceInterface` and `ModuleServerFormInterface` are
  deprecated in favour of the manifest (#679). They stay as adapters through
  1.x.

### Fixed

- **The welcome mail links to the port customers sign in on** (#638, fixed in
  #649). A panel that serves customers on another port than its API says so on
  its manifest: cPanel answers WHM on 2087 and customers on 2083, and the mail
  sent everybody to 2087. A server's own port is still the answer for a panel
  that declares none, and the test button reads the declared port too (#661).
- **A draft invoice could be billed twice** (#652): it has no number, so the
  guard that keeps the renewal run off an item already on an unsettled invoice
  read the empty name as "not on an invoice".
- **No payment reminder for a draft** (#653), and none on the day an invoice
  was issued (#708).
- **No affiliate commission on the gateway payment fee** (#654): it covers a
  cost, not a sale.
- **A credit note is never queued for KSeF as an ordinary invoice** (#670).
  KSeF takes a credit as a correcting document of its own shape; queued as an
  ordinary invoice it would have gone out with negative lines.
- **Invoice numbering with digits in front of `{num}`** (#680). The sequence
  was read as the trailing run of digits, so a format like `SD-20261{num:3}`
  counted itself: the next number after `SD-202610010` came out as
  `SD-20261202610011`.
- **The ticket reply the sender actually wrote** (#627, fixed in #658). A reply
  from a mail program carries the whole earlier conversation under it; the
  import cuts it at the quote, per department and on by default, and keeps the
  mail as it arrived beside the reply whenever anything was cut. A cut that
  would leave nothing is not made.
- **A reply threads onto the right ticket** (#689). Six digits after the word
  Ticket are now a whole number, so a longer reference in the subject no
  longer matches a ticket by its first six digits, and a subject padded with a
  long run of spaces can no longer exhaust the regular-expression backtrack
  limit.
- **Every file of a multi-file ticket message** is listed by the API and
  removed with the ticket (#688).
- **Deleting a ticket department that still holds tickets** names what is in
  the way instead of answering with a 500 (#687).
- **A client stayed Inactive while their service ran** (#682) when staff
  switched the status by hand.
- **The client list sorts by name** (#684). The sort key was a correlated
  subquery compared against itself, so every client had the same one and the
  column did nothing in either direction.
- **The clients Export CSV button** exports, and carries the list's filters
  (#685).
- **A module that throws while loading no longer kills discovery** for every
  other module (#690).
- **The contact form's honeypot works** (#698). The check had been there from
  the start; the field it checks was never in the form, so nothing ever filled
  it.
- The domain page's DNS button leads to the zone it would edit, or is not
  shown (#655). A retried transfer with no code says it was left to be started
  by hand rather than claiming the registrar has it (#656).
- The usage strip is drawn for every module that declares metrics, not only
  for the one legacy interface (#650), and its tiles are named with
  translation keys rather than English text.
- Admin forms disable their submit button while posting (#686), and the server
  sync page's owner column survives a module that reports a username instead
  (#691).
- German: the save button on the domain page said "Übersicht Domains" (#672),
  and the memory tile said "Erinnerung", which is a memory of something that
  happened.
- `laravel/framework` 13.46.0, `guzzlehttp/guzzle` 7.18.0, `guzzlehttp/psr7`
  2.13.7 and `nesbot/carbon` 3.15.2 (#643).

### Database changes

Three migrations, all additive and safe to run twice:

- `ticket_departments.import_trim_quotes` (default on) and
  `ticket_replies.original_message`, for the reply trimming (#658).
- `invoices.import_ref`, unique, so an imported invoice is found again on a
  second run (#675). This adds a unique index to `invoices`: on a shop with a
  long invoice history it is a table rewrite rather than an instant change,
  so allow a minute or two for it.
- `domain_pricing.margin_percent` and `domain_pricing.sync_prices` (default
  on), for the per-extension margin (#710).

### For operators

- **Nothing in this release needs an action after updating.** Every new
  behaviour is either off by default (the certificate check, Tor scoring) or
  keeps what the installation did before (the reminder stage, the per-extension
  margin and sync switch).
- **Two behaviours do change without a setting.** An emailed ticket reply is
  trimmed to the new text from the next import on, with the original kept and
  shown on the ticket; it can be switched off per department. And a quote
  accepted from now on gets an invoice due on your payment terms rather than a
  fixed thirty days.
- **Accepting an order by hand now needs a working queue worker.** Any shop
  taking paid orders already needed one; an installation on the `sync` queue
  still runs the setup inline.
- To record refunds made at the gateway, enable the events at the gateway:
  Stripe `charge.refunded`, `charge.dispute.created`, `charge.dispute.closed`;
  PayPal `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`,
  `CUSTOMER.DISPUTE.CREATED`; Razorpay `refund.processed`,
  `payment.dispute.lost`. Mollie needs nothing new.
- `composer test:parallel` runs the test suite's two passes in one command
  (#681).

### For theme and module authors

- `UsageProvider` is implemented by every shipped panel module. A module that
  declares a provider is polled through it and its legacy bulk `usageUpdate()`
  is not called. `metrics()` stays the declaration, `snapshot()` the reading.
- `ModuleManifest` carries `clientPanelPort`: the port a panel serves
  customers on, when that is not the port its API answers. The welcome mail
  and the connection test read it.
- A registrar module declares its configuration with `configSchema('registrar')`
  and names the methods a select may call with `optionSources()`. The legacy
  `getConfigFields()` is still the fallback.
- `ModuleOptionSourceInterface` and `ModuleServerFormInterface` are deprecated
  as of 1.37 and removed in 2.0; declare the same things on the manifest.
- `EmailPreSend` receives `messagename`, `mailable`, `reltype`, `relid` and
  `related`. Two new output hooks: `ClientAreaInvoiceDetailsOutput` and
  `AdminInvoicesControlsOutput`.
- A metric's `label` is rendered through the translator when it is a key, and
  printed as it is when it is not - so name it with a key.

### Views a theme may override that changed

- `admin/clients/index.blade.php`
- `admin/config/domain-pricing.blade.php`
- `admin/config/module-platform.blade.php`
- `admin/config/registrars.blade.php`
- `admin/config/ticket-departments.blade.php`
- `admin/domains/show.blade.php`
- `admin/invoices/index.blade.php`
- `admin/invoices/show.blade.php`
- `admin/layouts/app.blade.php`
- `admin/orders/show.blade.php`
- `admin/settings/general.blade.php`
- `admin/tickets/show.blade.php`
- `admin/whmcs-import/mapper.blade.php`
- `client/contact.blade.php`
- `client/domains/show.blade.php`
- `client/invoices/show.blade.php`
- `client/services/show.blade.php`
- `emails/ticket-opened.blade.php`
- `emails/ticket-reply.blade.php`

## 1.37.0 — 2026-12-11

Nine reviewed pull requests. The module platform is now carrying real work:
cPanel and Plesk report usage through it, and every built-in server type
declares its own form profile, so the core no longer keeps a table of module
names. Sign-up abuse got two defences, both off or harmless by default: a
sign-up whose address is not proven gets the verification mail and nothing
else, and an operator can refuse sign-up and mailing forms from Tor exit
nodes. The installer accepts the operating systems people actually run today,
and the documentation site builds again after thirteen days of failing.

### Added

- **Tor exit nodes can be refused** on the sign-up and mailing forms (#633).
  Off by default, and off means nothing happens: no list is downloaded while
  the setting is unset. The downloaded list is validated before it replaces
  anything (every line a valid IP address, a minimum count), a failed refresh
  keeps the previous list, and an empty or missing list lets everybody
  through. It scores nothing and changes no fraud rule.
- **cPanel and Plesk report usage through the platform provider** (#634,
  #639). The same figures as before, now declared as metrics: cPanel reads
  `listaccts` and `showbw` once per server per poll, Plesk reads the client
  statistics the panel offers. An account the panel does not list writes
  nothing rather than reporting zero usage.
- **A theme can publish legal documents in more languages** (#635). A `legal`
  block in `theme.json` names the locales, the effective date and each
  document's title and description. The core reads it as data and never
  executes theme code; a theme cannot add a document route.
- **`AfterClientMerge`** runs after a client merge, with both clients and the
  two ids under the names WHMCS uses (#631).
- Polish currency names in the legal documents (#635).

### Changed

- **Every built-in server type declares its own server-form profile** (#629):
  cPanel, Plesk, DirectAdmin, aaPanel and Vultr join Panelica, Proxmox and
  HestiaCP on the manifest. The form's built-in table is down to the generic
  fallback.
- **A sign-up whose address is not proven gets the verification mail only**
  (#632). The welcome mail waits for the verification, the password-reset form
  sends at most one mail a day to that address, and no ticket is opened.
  Accounts staff create, and everyone who existed before, are untouched: they
  keep the reset link they set their password from. This closes the hole where
  a bot filled the sign-up form with a stranger's address and then used every
  form on the site to mail that stranger.
- **The invoice form's client items start collapsed** (#636), with the
  ticked items still submitted and the keyboard able to open the panel.
- **The installer accepts current systems and the system's own PHP.** It reads
  a lower bound now - Ubuntu 22.04 or newer, Debian 12 or newer, AlmaLinux,
  Rocky Linux or CentOS Stream 9 or newer - instead of naming two Ubuntu
  releases, which turned Ubuntu 26.04 LTS away although it carries everything
  PNLCS needs. PHP is no longer asked for by number: it installs the newest
  the system itself packages as long as that is 8.4 or newer, and only adds
  the ondrej PPA or the sury repository when the system has nothing new
  enough (Ubuntu and Debian; AlmaLinux, Rocky Linux and CentOS Stream still
  get PHP 8.4 from Remi every time). Ubuntu 26.04 therefore installs PHP 8.5 from Ubuntu, with no
  third-party repository; Ubuntu 22.04 and 24.04, Debian 12 and 13 and
  AlmaLinux 9 behave exactly as they did.

### Fixed

- **The documentation site builds again.** `mkdocs build --strict` had failed
  on every run since 29 November, so the published documentation was thirteen
  days stale: a nav entry indented four spaces where its siblings use six, a
  nav title with an unquoted colon, and a link in the module-manifest ADR
  pointing one directory too high. The aaPanel module guide, in the repository
  since October and in no menu, is now in the navigation.
- **A server type whose module cannot declare a profile keeps its
  description.** Moving the last profiles onto the manifest left two reachable
  types with nothing to describe them: CyberPanel, which has no module at all
  but stays choosable while a server carries the type, and any module an
  operator has switched off while its servers still exist. The form offered
  port 8443 and generic labels for them while the connection test knocked on
  the right port.

### Database changes

One migration, additive and safe to run twice:

- `users.signup_verification_pending`, a boolean defaulting to false, for a
  login opened through the sign-up form whose address is not proven yet
  (#632). Existing rows keep their behaviour; the rollback drops the column.

### For operators

- **Tor exit blocking** is a new setting under *Settings → General*, off by
  default. Turning it on schedules the list refresh; nothing is downloaded
  while it is off.
- **A fresh install on Ubuntu 26.04 LTS** now works, and installs PHP 8.5
  from Ubuntu. Nothing changes for an existing install, whatever it runs on.
- Nothing in this release needs an operator action after updating.

### For theme and module authors

- `UsageProvider` is implemented by HestiaCP, cPanel and Plesk. A module that
  declares a provider is polled through it; its legacy bulk `usageUpdate()` is
  not called. `metrics()` stays the declaration, `snapshot()` the reading.
- `ServerFormProfile` on the manifest is how a server module describes its
  form. The core's table keeps only the generic fallback and CyberPanel, a
  legacy type with no module. Profiles are now collected from switched-off
  modules too, so a server of that type still shows the right fields.
- `theme.json` may carry a `legal` block: `locales`, `revised` and
  `documents` (existing slugs only, each `[title, description]`). Body views
  live at `views/legal/<locale>/<slug>.blade.php`. See
  [Themes](docs/developer/themes.md).
- `AfterClientMerge` is a new hook. See
  [Hooks](docs/developer/hooks.md).

### Views a theme may override that changed

- `admin/config/servers.blade.php`
- `admin/invoices/create.blade.php`
- `admin/settings/general.blade.php`
- `legal/document.blade.php`
- `legal/index.blade.php`

## 1.36.0 — 2026-12-09

A feature release of sixty-seven reviewed pull requests, the largest so far.
Three themes run through it. Billing gained the terms a business customer
expects: a due date that can land at the end of the month, payment terms per
client, renewal invoices prepared as drafts for staff to check, a credit note
for a refund, and a run staff can start themselves for one customer or for
all. Support gained the things an operator does every day and had to do in the
database: edit or remove a single message, split a thread, merge two tickets,
and a retention rule for closed ones. And the module platform grew up: one
manifest where a module declares what it can do, with the old interfaces
adapted behind it, so nothing written against 1.35 has to change.

Alongside those, a mail-import hardening worth calling out on its own: a
folded header line could be read as a field of its own, and because the
importer trusts `From` to say who is writing, a crafted message could have a
reply appended to another customer's ticket (#585).

Everything new in this release is off until an operator turns it on, except
where a default was already the behaviour. Sign-in records older than a year
are the one exception that begins on its own; it is under *For operators*.

### Added

- **Payment terms per client, and due dates at the end of the month.** A
  general switch moves an invoice's due date to the last day of the month it
  lands in - "30 days end of month", an invoice of 1 February due on 31 March -
  and a client can carry its own days and its own end-of-month answer, each
  falling back to the general setting. Read in one place, so renewals, invoices
  raised by hand, the admin's new-invoice form, addon invoices and a reopened
  order all agree (#588).
- **Staff can move the due date of an invoice still to be paid**, with the
  reminder stages reset so the new date gets its reminders, and an overdue
  invoice given a date ahead stops being overdue (#589).
- **Renewal invoices can be prepared as drafts.** With the switch on, the
  nightly run leaves drafts without a number; staff check them, delete the
  wrong ones and issue the rest, which is when they are numbered, dated and
  mailed. A deleted draft leaves no hole in the number series (#590).
- **A refund can issue its credit note**: an invoice of the same series with
  the original's lines in the negative, in proportion for a partial refund,
  settled as it is born, naming the invoice it takes back and mailed as a PDF.
  Off by default (#601).
- **The due-invoice run from the admin**, for every client or for one, with a
  summary of what it created. The button, the nightly command and the API now
  share one lock, so two runs can no longer bill the same renewal twice
  (#608).
- **An invoice can bill a client's own services, add-ons and domains**, chosen
  on the create screen and priced by the renewal run's own code, so paying a
  hand-made invoice renews them exactly as a renewal invoice would. An item
  already on an open invoice is refused, naming that invoice (#609).
- **Whole calendar months on the billing day**, for a shop that bills a month
  at a time, and **a renewal notice before it** that lists what the next run
  will invoice (#597).
- **The standard VAT rates of the EU member states, kept up to date** from the
  Commission's own database with a public list as a fallback. Off by default,
  with a dry run, rates believed only between 15% and 30%, and the shop's own
  country never written by the cron - only reported to staff (#602).
- **Consumers can withdraw from an order online**, as Directive (EU) 2023/2673
  requires for distance contracts: for fourteen days a private customer finds
  the form in the client area, gets an immediate confirmation by email, and
  staff get a high-priority ticket. The panel records and tells; it cancels and
  refunds nothing by itself. Off by default (#604).
- **A plan change keeps or chooses its configurable options**, at the new
  product's prices, with a choice the service already has keeping the price it
  has - and a change nobody has paid for is not forced through when the server
  refuses it (#598).
- **A product can renew its free domain free too**, renewing it at the
  registrar directly, because a domain at no charge never reaches a renewal
  invoice and so never renewed at all (#606).
- **First-login invitations for accounts brought in from another system**: a
  command that mails every active account with no login, or a link staff hand
  over themselves, and the first login accepted becomes the account's owner
  (#595).
- **Contacts and logins on the admin client page.** Staff can see and edit a
  client's contacts, with the client area's own rules; the logins are listed
  read-only, because what each may do is the account owner's grant (#611).
- **Two client accounts can be merged** into the one the customer keeps, off by
  default, showing what would move with a count per type, asking staff to type
  the id of the account being emptied, and running in one transaction. Stored
  cards do not move and references to them are cleared, so nothing charges the
  old account's card for the kept one (#626).
- **Staff can edit or remove a single ticket message.** An edit keeps the text
  it replaced and shows who changed it and when; removing takes the text, its
  earlier versions and its files and leaves a line where the message was -
  which is how a password a customer pasted leaves the thread. Behind a new
  `edit_ticket_messages` permission (#624).
- **Split a ticket, merge two tickets**, from the ticket page: replies move
  into a new ticket with their files and dates, or this ticket folds into
  another of the same customer, which survives with its status, department and
  assignee (#625).
- **A retention rule for closed tickets**: nothing, only the attachments, or
  the whole ticket, a chosen number of days after it was last touched, with
  the card saying what a run would remove before anything is removed (#623).
- **Markdown in announcements**, converted when shown with every typed tag
  escaped and `javascript:`, `data:`, `vbscript:` and `file:` links dropped
  (#607).
- **Admin lists sort by clicking a column heading** - clients, services,
  invoices, domains and tickets - with one `?sort=&dir=` convention, an
  allow-list of sortable columns per list and the order remembered per list
  (#610).
- **Support departments in the customer's language** (#591), and **the
  Panelica resource card on the product page translated** in the five complete
  languages (#622, issue #587).
- **A payment fee per gateway**, charged as its own line and dropped when the
  invoice is paid by other means (#584).
- **A setting for who has to give a billing address** - everybody, customers
  only, or nobody (#583).
- **A notice before a service is terminated**, with the date, and a product
  that can promise that notice (#582).
- **A bank transfer reference can be the invoice number** instead of the short
  prefix-and-id code, for a shop whose numbers are already short (#594).
- **The proforma scheme can cover new purchases only**, leaving renewals and
  invoices staff write as VAT invoices (#599).
- **A switch for the domain renewal reminders** (#593), and **the default
  registrar is set on the registrars page** (#569).
- **A number format that follows the language of the page**, so a shop billing
  in euro and selling in several languages prints each reader's own format
  (#553).
- **A product can be set never to suspend automatically** (#555), and **a paid
  service is unsuspended as soon as the payment is recorded** rather than at
  the next sweep (#556).
- **`updateclient` takes `taxexempt` and client custom fields, `addproduct`
  takes `hidden`**, as the WHMCS API does, with the custom fields accepted in
  WHMCS's own encoding (#592, #600).
- **Sign-ins are pruned with the other logs** after a year (#605).
- **One module manifest.** A module declares its server-form profile, its
  dynamic option sources, its usage provider and a reference to its settings
  schema on a single contract; a resolver adapts whatever interfaces a module
  implements today, member by member, so a module written against 1.35 keeps
  working untouched. Usage is declared with `metrics()` and read with
  `snapshot()`, which only the poller and the live-usage endpoint call.
  Proxmox, Panelica and HestiaCP now declare their server form on the manifest
  (#546, #550, #552, #620, #621).

### Changed

- The three built-in server-form profiles left the admin page's script table
  and are declared by their modules; the modules that have not moved keep
  theirs (#621).
- `Ticket::replies()` reads in time order, then by id, so a merged or split
  thread reads in the order it was written (#625).
- A draft invoice is no longer mailed, and neither bulk nor single actions
  treat a draft as an ordinary invoice (#590).
- The admin service page's status actions are grouped and icon-led, with Delete
  out of "Manage Status" (#551).
- `geninvoices` answers 409 while another run is in progress (#608).

### Fixed

- **A folded header line could be read as a field of its own.** After a
  repeated header the importer fell through and read a continuation line -
  which begins with a space - as a new field, so a crafted message could put a
  `From` the panel trusts where the mail server never saw one. Because `From`
  decides who may reply to a ticket, that allowed a reply on another
  customer's thread. Seven tests cover it (#585, reported by RedLotus Austin).
- **Every file on a ticket downloads.** Mail import keeps several paths in one
  column; the client page handed the whole column to the disk, so a message
  with more than one file showed a link that never worked (#613). Staff could
  not see or add ticket attachments at all (#581).
- **ResellerClub reported every domain as registered.** Availability went to
  the wrong host and sent `domain-name[0]` instead of `domain-name`, and an
  unanswered lookup was read as a registration rather than as no answer
  (#618, issue #617).
- A held or refused domain transfer can be retried from the admin, as a
  registration already could (#612, #568).
- A TLD saved as "manual" by a CSV import is read the way the pricing form
  means it, so lookup and order no longer name different registrars (#616).
- A legacy module value stays selected on the product edit form instead of the
  select opening on its first option and overwriting what was stored (#615).
- A module's server-form profile is laid over the defaults, so a profile that
  names only what it changes no longer hides the Username field (#614).
- A module's product settings appear on the product create form, not only when
  editing (#572); a module field's label and description are translated when
  they name a translation key (#573); a read-only field is not taken from the
  form (#574); and a credential declaration that throws falls back to the
  legacy check instead of being cached as "no credentials" (#576).
- A server's module credentials are removed when the server is deleted (#575).
- A promotion's usage cap is re-checked as the discount is written, in one
  statement (#578, reported by George Chen).
- Choosing which stored card pays a service needs the invoices permission
  (#579).
- A catalog line without a VAT label no longer leaves the select at 0% while
  the summary adds the shop rate (#580).
- The product feed answers a bad query with JSON and reads the language in
  lower case (#577).
- Copying a product copies its relations, and the copy can stay visible (#557).
- A Panelica reseller product with no plan is refused once instead of being
  retried (#570), and reseller accounts are marked in the list of accounts to
  link (#571).
- `updateclient` refuses an over-long `customfields` string before decoding it
  (#600).
- A cancelled paid order tells staff what is owed back (#603).

### Database changes

Seventeen migrations, all additive and safe to run twice:

- `domains.included_with_service_id`, for a free domain that renews with its
  service (#606).
- `service_usage_metrics`, with `icon` and `icon_client`, for the metrics a
  module declares (#552).
- `products.suspend_after_days` widened to a signed integer so `-1` can mean
  "never"; its rollback puts negative values back to null first (#555).
- `products.terminate_notice_days`, `services.termination_notice_sent_at` and
  `services.termination_notice_date`, with the notice's email template (#582).
- `clients.payment_terms_days` and `clients.payment_terms_end_of_month` (#588).
- `ticket_department_translations`, one row per department and language (#591).
- `upgrades.options`, the selection a plan change carries (#598).
- `invoices.credited_invoice_id`, pointing a credit note at what it takes back
  (#601).
- `orders.withdrawal_requested_at`, `withdrawal_ip` and `withdrawal_ticket_id`
  (#604).
- `products.free_domain_renewals` (#606).
- `ticket_message_revisions`, with `edited_at`, `editor` and `removed_at` on
  `tickets` and `ticket_replies` (#624).
- Email templates created through the model, so the shipped translations are
  copied into every language an installation has: Account Invitation, Renewal
  Notice, Credit Note, Withdrawal Received and the termination notice.

### For operators

- **Sign-in records older than a year are deleted from the first nightly run
  after this release.** They hold the IP address and browser a login came
  from, which is why a year is the default; `retention_user_logins_days` on
  *Logs > Log retention* changes it, and 0 keeps them for ever (#605).
- Everything else new is off until it is switched on: end-of-month due dates,
  draft renewal invoices, credit notes on refund, the EU VAT update, online
  withdrawal, proforma for new purchases only, client merging, the closed-ticket
  retention, and whole-month billing. The domain renewal reminders and the
  bank-transfer reference keep their present behaviour unless changed.
- Merging two client accounts cannot be undone and is off by default
  (`ClientMergeEnabled`). It needs the *delete clients* permission, shows what
  would move before it moves anything, and asks staff to type the id of the
  account being emptied. Stored cards stay with the emptied account; the
  customer adds the card again on the account that was kept. The emptied
  account is closed, not deleted, and keeps its activity log (#626).
- The closed-ticket retention deletes customer conversations or their files
  when it is on. The card says what a run would remove before anything is
  removed, and `pnlcs:prune-logs --dry-run` prints the same (#623).
- A new admin permission, `edit_ticket_messages`, allows editing and removing
  single ticket messages. Full administrators have it; every other role has to
  be given it. *Support > Ticket statuses* decides whether customers see that
  a message was edited or removed; it is on (#624).
- The EU VAT update is a scheduled command and asks the Commission's database,
  with a public list as a fallback. It never writes the shop's own country's
  rate - it tells staff instead, once per published value (#602).

### For theme and module authors

- **`ModuleManifestInterface` is the way to declare a capability from now on.**
  `ModuleServerFormInterface`, `ModuleOptionSourceInterface` and
  `ModuleUsageInterface` all still work and are adapted into the manifest;
  `ModuleUsageInterface` is deprecated and will be removed in 2.0. A module
  migrates one capability at a time. The decision and its reasons are in
  `docs/developer/adr/0001-module-manifest.md` (#552, #620, #621).
- `UsageProvider` splits declaration from reading: `metrics()` is safe to call
  while a page renders, `snapshot(Service)` performs I/O and is called only by
  the poller and the live-usage endpoint. A metric may still name
  `legacy_used` / `legacy_limit` to keep feeding the disk and bandwidth columns
  billing reads; only those four columns are accepted (#552).
- `App\Support\SafeMarkdown` is the one place Markdown becomes HTML, shared by
  announcements and product descriptions, with input HTML escaped and unsafe
  link schemes dropped (#607).
- `App\Support\ListSorting` is the shared sorting piece: an allow-list per
  list, a tie-breaker on the primary key, and the order carried on the
  pagination links (#610).
- `App\Support\ContactForm` holds the contact rules both the client area and
  the admin side use (#611).
- `docs/developer/modules-platform.md` and `modules-migration.md` were
  corrected to describe what the code does rather than what was planned: the
  lifecycle contract is not called yet, only the server and product scopes are
  stored, `visible_if` applies on validation and save but the form still shows
  every field, and nothing redacts secrets on the way to logs (#586).

### Views a theme may override that changed

- `client/tickets/show.blade.php` lists each attachment by name, and shows the
  edited and removed marks (#613, #624). A theme that has not adopted the marks
  shows a removed reply as an empty message.
- `client/tickets/index.blade.php`, `client/tickets/create.blade.php` and
  `client/contact.blade.php` read the department's translated name (#591).
- `client/announcements/index.blade.php` and `show.blade.php` render Markdown
  (#607).
- `client/services/show.blade.php` gains the declared usage tiles (#552) and
  `client/services/upgrade.blade.php` the configurable options of a plan change
  (#598).
- `client/invoices/show.blade.php` and `pdf/invoice.blade.php` show a credit
  note as what it is (#601).
- `client/layouts/app.blade.php` carries the withdrawal notice while online
  withdrawal is on, and `client/withdrawal/show.blade.php` is new (#604).
- `client/cart/checkout.blade.php`, `client/account/profile.blade.php` and
  `client/partials/billing-address-fields.blade.php` follow the billing-address
  setting (#583).
- New emails: `emails/account-invitation.blade.php` (#595),
  `emails/credit-note.blade.php` (#601),
  `emails/renewal-notice.blade.php` (#597),
  `emails/service-termination-notice.blade.php` (#582) and
  `emails/withdrawal-received.blade.php` (#604).
  `emails/ticket-opened.blade.php` reads the department's translated name
  (#591).

## 1.35.0 — 2026-12-02

A feature release of twenty-four reviewed pull requests: the first module to
carry out an add-on by itself (a dedicated IPv4 address on Panelica), a
publishable product feed for a marketing site, a stored card per service, one
combined receipt for a paid proforma, and the beginnings of a module platform
that lets a module declare its own configuration instead of the core carrying a
block for it. Alongside those, ten fixes across the bank payments add-on, the
domain registrar paths and the panel module, one of which stops a payment
reaching an invoice twice and one of which keeps a transfer in the queue
instead of taking it out.

Two of the changes make the panel stop doing something it did before, both
deliberately: a registrar whose switch is off is no longer asked about
availability or sent a paid domain, and a domain lookup no longer falls back to
DomainNameAPI when no default registrar is set. Both are described under *For
operators*.

The add-on fulfilment integration that 1.34.0's notes credited to #521 was
merged forty minutes after that release was cut, so its code ships here.

### Added

- **A dedicated IPv4 address can be sold as an add-on.** The Panelica module
  reserves a free address on the panel, assigns it to the account and verifies
  the panel agrees, and takes it back when the add-on is cancelled - the first
  server module to carry out an add-on through the fulfilment contract 1.34.0
  introduced. Every step records what it did, so an apply that fails halfway
  does not leave an address attached to nobody (#523).
- **Product Feed, the catalogue as public JSON.** A bundled add-on, inactive
  until an operator switches it on, serving `GET /feed/products.json` so a
  website built elsewhere can print the prices the order form actually charges:
  the visible products of the groups it publishes, their configurable options
  and add-ons, prices per cycle in the shop currency, and the order link.
  Throttled to 60 requests a minute, cached for a configurable number of
  minutes, and read by a browser from another domain only from an origin the
  operator lists - the allowed list starts empty. A price a product is not sold
  at on some cycle is left out rather than published as -1 (#538).
- **Each service can be charged to its own stored card.** A customer with more
  than one card can have one service renewed on one card and another on a
  second, chosen on the service page; staff set it on the service form. The
  renewal run then keeps services with different cards on separate invoices and
  writes the card onto the invoice, which the charger already honours. Removing
  a card puts the services that named it back on the default (#540).
- **One receipt for a paid proforma, with the VAT invoice attached.** Instead of
  a payment confirmation followed by a separate invoice-created mail, one
  message carries both numbers and the VAT invoice as a PDF. **It is off:**
  the switch is on Settings → General, and an installation that leaves it alone
  keeps the two mails exactly as they are. A top-up, which has no VAT invoice,
  keeps the ordinary confirmation (#539).
- **A gateway can be given the name the customer should read.** "Display name"
  on each gateway's settings card, used at checkout, on the invoice and in the
  admin lists. Left empty it is the translated name, as before, so nothing
  changes for an installation that does not set one. One name for every
  language, because it is a brand rather than a translation (issue #522).
- **`getproducts` can be asked for the public catalogue.** `?visible=1` returns
  only the products the store shows, for an integration that wants the
  catalogue rather than the stock list. Without it the endpoint answers exactly
  as before (issue #525).
- **A proforma can be deleted.** An unpaid proforma that raised no VAT invoice
  can be removed from the invoice page, with seven refusals in front of it -
  anything paid, part-paid, already converted or carrying a transaction stays
  (#526).
- **A module platform, for modules to build on.** Declarative configuration
  schemas, encrypted credentials, generic server and product forms, a
  result/retry contract, an atomic claim and lease on the module queue, typed
  UI slots and lifecycle contracts, with `php artisan module:check`,
  `module:migration-status` and `module:migrate-config` and a **Configuration →
  Module platform** page listing what every installed module declares. No
  built-in module is moved onto it in this release: each one keeps its current
  path, and the page reports it as legacy (#546).
- **Pending and failed KSeF submissions are listed** on the sent tab, in the
  month they were queued, so the Resend button can be reached at all (#529).
- **The settings page says when WhatsApp verification is switched on but not
  offered**, which happens while the business number, app secret or verify
  token is missing (#535).

### Changed

- **Each module type's switch lives on that type's own page.** The combined
  modules screen goes; switching an SSL module on or off moves to the SSL page,
  where it refuses to switch off a module a product still uses (#524).
- **The bank payments add-on names the mode it is running in** instead of
  always saying test mode, and the test-mode warning appears only in test mode.
  Its activation and upgrade messages are translated rather than Polish, and an
  invalid camt.053 file now says so instead of showing a translation key
  (#532).
- **The consolidated billing hint says what it does not do**: renewal dates are
  not moved to the billing day, only the invoice comes earlier. Nine languages
  (#530).

### Fixed

- **A statement import no longer books an e-mailed transfer twice.** Transfers
  read from a bank's e-mails carry that mailbox's bank while a Standard (auto)
  statement names none, so importing one stored a second copy of every transfer
  already received by e-mail - and the matcher then ran on the copy, which is
  how one payment reaches an invoice twice. A standard file now confirms those
  rows, and a named bank also recognises what a standard import stored (#528).
- **The payment reference the transfer instructions print is matched.** The
  instructions ask the customer for `payment_ref()` - the prefix and the
  invoice id - while the matcher looked only for the invoice number, so a
  customer who copied the reference exactly as asked produced a transfer
  without a number match, which is one of the three facts an automatic match
  needs (#527).
- **Rejecting one candidate invoice keeps the transfer in the queue.** It used
  to mark the transfer itself rejected, which took the money out of the queue
  and made the other candidates unreachable. The status now follows what is
  left; removing the transfer is still the separate dismiss action (#531).
- **A switched-off registrar is not asked about availability, and is not sent a
  paid domain.** Its credentials may be gone and the operator chose to stop
  using it. A lookup falls back to RDAP and WHOIS; an ordered domain waits as
  Pending with the registration-failed notification, rather than being marked
  active without being registered (#534, #541).
- **A domain lookup needs a default registrar to use one.** The availability
  check fell back to DomainNameAPI for any TLD without a registrar of its own,
  which the order path never did - so it was asking a registrar that would
  never have registered the name (#542).
- **A mailbox server address is checked before it reaches IMAP.** The host went
  into the connection string unchecked, so a value like
  `imap.example.test/novalidate-cert` turned certificate validation off for a
  mailbox whose own setting said it was on. Validated on the form and again at
  connection time, so a row written by the API or by hand cannot do it either
  (#536).
- **A module switch asks for the permission of that module type's own page.**
  One permission switched every type, so an administrator allowed only into
  Settings could turn a payment gateway on (#544).
- **An add-on runs only on the module it was set up for.** The same operation
  and parameter mean different things to different modules, and nothing
  compared the add-on's module with the service's (#537).
- **A reseller product opens a reseller account.** The Panelica module sent no
  role, so a customer who bought a reseller plan got an ordinary account and
  could resell nothing. It also refuses a reseller product with no plan before
  anything is created, because the panel gives a reseller its limits from its
  plan (#545).
- **Cancelling an IPv4 add-on whose apply never reserved an address closes
  cleanly** instead of ending in manual review for an address that was never
  taken (#543).
- **What a module hands the queue is bounded.** An error code longer than the
  column made the queue throw on the very update that records the failure, and
  a negative or enormous retry delay either scheduled the retry in the past or
  could not be stored at all. An exception whose message can never come right
  is also given up on at once again, rather than retried to the attempt limit.
- **The add-on and server module menu entries mark the page they are on**, and
  the sync-addon-due-dates command describes what it actually does (#533).

### Database changes

Three additive migrations, each with a working `down()`, none of them touching
data an operator entered:

- `services.pay_method_id`, nullable, with an index and deliberately no foreign
  key - payment methods are soft deleted, so a cascade would never fire, and
  removing a card clears the column itself (#540).
- `module_credentials`, new, one encrypted value per module credential that
  does not map to an existing server column (#546).
- `module_queue` gains `locked_until`, `locked_by` and `error_code` for the
  claim and lease and the module's own error code (#546).

### For operators

- **Two registrar behaviours changed on purpose.** If a TLD's price row names a
  registrar whose switch is off on Configuration → Registrars, ordered domains
  for that TLD now wait for staff instead of being registered, and the
  registration-failed notification says so. If no default registrar is set,
  domain lookups for a TLD without one answer from RDAP and WHOIS instead of
  DomainNameAPI. Both are settings you can see and change on the registrars
  page.
- **Product Feed and the combined proforma receipt are both off** until you
  switch them on. So is the module platform, in the sense that no built-in
  module uses it yet.
- **A card pinned to a service is the customer's own choice.** Staff can set it
  on the service form, but not from a session signed in as the customer, the
  same rule that already applies to storing a card.

### For theme and module authors

- **Seven new interfaces describe a module to the platform**:
  `ModuleConfigProviderInterface`, `ModuleCapabilitiesInterface`,
  `ModuleAdminPanelInterface`, `ModuleClientAreaInterface`,
  `ModuleLifecycleInterface`, `ModuleValidationInterface` and
  `ModuleProductPanelInterface`. A module that implements none of them behaves
  exactly as it does today - the legacy form, the legacy credential map and the
  hardcoded product cards all still work. `docs/developer/modules-platform.md`
  and `docs/developer/modules-migration.md` describe both paths.
- **A module may now state its retry policy** in the result it returns:
  `retryable`, `retry_after` and `error_code`, read by the queue instead of
  being guessed from the message. Saying nothing keeps the previous behaviour.
  `retry_after` is read as seconds, a negative value is ignored and anything
  over a day is capped; `error_code` is cut to 64 characters.

### Views a theme may override that changed

- `client/services/show.blade.php` gains the card picker for the service, shown
  only when the customer has a choice to make (#540).
- `emails/proforma-paid.blade.php` is new, used only while the combined receipt
  is switched on (#539).
- `admin/config/modules.blade.php`, `admin/config/ssl-modules.blade.php`,
  `admin/config/addon-modules.blade.php` and `admin/config/gateways.blade.php`
  changed with the module switch move and the gateway display name (#524, issue
  #522).
- `admin/config/servers.blade.php` and `admin/products/edit.blade.php` gained
  the platform's generic field blocks, which render nothing for a module
  without a schema (#546).

## 1.34.0 — 2026-11-29

A feature release: eleven reviewed pull requests, all from
[@hedon77](https://github.com/hedon77), and all of it on the operator's side of
the panel - nothing in the customer area changed, and no view a theme overrides
was touched.

An administrator can remember a browser instead of typing the second factor at
every sign-in, and read a month of their account's own activity. The bank
payments add-on learns to read statement files - CSV, MT940 and ISO 20022
camt.053 - alongside the e-mail notifications it already read. The catalogue of
billable items gets its own page with groups and sorting. And a product add-on
can now be carried out by the server module that owns the service rather than
by hand, though that last one ships switched off: the machinery is here, the
switch is yours.

### Added

- **A browser can be trusted for the second factor.** On the 2FA challenge, an
  administrator can remember that browser for 1 to 365 days (30 by default) -
  and only after the code has been accepted. The cookie carries a 64-character
  random token, the database keeps only its SHA-256 hash scoped to that one
  administrator, and the cookie is HttpOnly, SameSite=Lax and Secure where the
  request or the session is. My Account lists the remembered browsers with the
  address and agent they were last used from, and removes each one. Any change
  to the password or the second factor, and switching 2FA off, deletes every
  remembered browser (#510).
- **An account's own activity, kept 31 days.** Sign-ins - saying whether the
  second factor was typed or came from a trusted browser - sign-outs, password,
  profile and two-factor changes, on My Account, for that administrator alone
  (#510).
- **Statement files import through the same pipeline as the e-mails.** One Bank
  / parser selector whose first option, Standard (auto), recognises CSV, MT940
  or ISO 20022 camt.053 from the file itself; the camt.053 XML is validated
  against the bundled official schema before a value is read. A row that
  matches a transfer already known from an e-mail does not become a second
  transaction: it marks that one as confirmed by the statement, with the source
  and file recorded, and the queue can be filtered by confirmed or unconfirmed.
  A verification-only import does nothing else. Polish split-VAT titles are
  reduced to the invoice number, with the VAT amount and payer identifier kept
  in `raw_payload` (#514).
- **The invoice item catalogue has its own page.** Groups and one level of
  subgroups, sorting by name, price or group, and a page size that is
  remembered. Deleting a group detaches its items rather than deleting them; a
  group with subgroups, and a third level, are refused (#515).
- **A product add-on can be fulfilled by the service's own module.** An add-on
  marked for automatic fulfilment is applied when its invoice is paid, when the
  service is activated, or when staff accept the order by hand, and the removal
  is queued when it is cancelled. Staff get an executions list, a detail page
  with every attempt and its sanitised payloads, and a retry. **It is off:**
  `ADDONS_FULFILLMENT_ENABLED` defaults to false and every entry point checks
  it, so an installation that does not turn it on behaves exactly as before
  (#520, #521).
- **Add-ons and Server modules have their own menu entries**, and the add-on
  and SSL pages use the collapsible card layout the gateway and registrar pages
  already used - a single SSL module no longer stretches across the width.
  Extensions becomes Add-ons in English, Polish, Turkish and Chinese; German
  keeps Erweiterungen, which is the word (#513).

### Changed

- **The bank payments queue can let a transfer go, and take it back.** Not
  every transfer the bank reports is a service payment; one can be removed from
  the queue with the reason recorded, and - because a mistake must not need SQL
  - a removed transfer can be restored, which puts it back in the queue and
  matches it again. A booked transfer is refused either way (#511, #516).
- **Learned payers moved into the page header** where it can be seen, and the
  status filter has a row of its own (#511).
- **The add-on describes what it reads**: e-mail notifications and CSV, MT940
  and CAMT.053 statements, in all five languages (#518).

### Fixed

- **Two identical transfers are two transfers.** The duplicate check compared
  bank, date, amount, currency and title, so a customer paying the same invoice
  twice on the same day with the same title had the second payment counted as a
  duplicate and dropped - exactly the overpayment somebody has to refund,
  invisible. A row is now a duplicate only while the rows already stored cover
  its position in the statement, so two identical entries import as two and
  re-importing a file still imports nothing (#516).
- **A booking cannot exceed the money the transfer brought.** The amount an
  operator sets may exceed the invoice balance - that is an overpayment and
  leaves a credit - but not the transfer itself; nothing checked it, and 2,000
  typed against a 1,234.87 transfer was booked in full. The limit is now what
  is left of that transfer, so splitting one across invoices still works.
- **Choosing one matching status answered with a 500.** The status arrived as a
  string where a list was expected (#511).
- **An import result is shown once**, not twice: the admin layout already
  prints it for every page (#519).
- **The combined modules page is reachable again** from Configuration and the
  sidebar - 1.33.0's menu change left it URL-only (#517).
- **The line unit on an untaxed invoice** and the credentials card of a
  deployed app both carry the real value rather than a default: the card uses
  the port the deployment actually got, not the template's own.

### Database changes

Eight additive migrations, each with a working `down()`, none of them touching
data an operator entered:

- `admin_trusted_devices`, `admin_activity_logs` (#510).
- `invoice_item_groups`, and a nullable `invoice_item_group_id` on
  `invoice_products` (#515).
- `product_addons` and `service_addons` gain fulfilment columns;
  `service_addon_executions` and `service_addon_execution_attempts` are new,
  with a `claim_token` column on the first (#520).

The bank payments add-on brings four migrations of its own, applied when the
add-on is active: the statement source and file on `bank_transactions`, the
verification columns, a clean-up of stored split-VAT titles - the invoice
number stays, the rest moves into `raw_payload`, and the original combined
title is not recoverable - and a backfill that marks e-mail transfers confirmed
where a CSV row already covered them (#514).

### For operators

- **`ADDONS_FULFILLMENT_ENABLED` is the switch for add-on fulfilment.** With it
  off, nothing in this release acts on a payment, an activation or a
  cancellation. With it on, only add-ons explicitly marked for automatic
  fulfilment are carried out, and only on an active service whose invoice is
  paid and which has not been applied before - a renewal payment never applies
  the effect twice. `pnlcs:addon-executions:process` runs the queue; the
  scheduler calls it every five minutes.
- Trusted browsers are per administrator and can be removed from My Account at
  any time; changing a password or the second factor removes all of them
  without being asked.

### For theme and module authors

- **`App\Contracts\ServiceAddonModuleInterface` is new.** A server module that
  can carry out an add-on implements `validateAddon()`, `applyAddon()` and
  `removeAddon()`, each taking the service and an `App\Support\Addons\
  AddonInstruction` (operation, parameter, value, unit, options) and returning
  the usual `['success' => bool, 'message' => string, 'data' => array]`. A
  module that does not implement it is reported as unsupported and nothing is
  attempted. `docs/developer/addon-executor.md` has the worked example.
- A module's returned `data` may carry `retryable` and `manual_required`; the
  executor uses them to decide between a retry, a failure and a request for
  manual work.
- `AddonExecutionService` never calls `PaymentService` and never writes to an
  invoice. Fulfilment is technical work beside the money, not part of it.

### Views a theme may override that changed

None. Everything in this release is in the admin area or the bank payments
add-on's own views.

## 1.33.0 — 2026-11-28

A feature release: fourteen reviewed pull requests, from three contributors.
The large one is bank payment reconciliation — an add-on that reads the bank's
own notification e-mails, matches each incoming transfer to an open invoice and
books it through the ordinary payment path, with a posting window, a review
queue and three modes, the first of which books nothing at all. Alongside it
the KSeF screen now imports what the registry holds instead of only what we
sent, an add-on can publish its link into any of the six admin menus without a
core edit, every outgoing subject carries the company name, and a customer can
verify a phone number by sending a code on WhatsApp.

No release of this series was on the beta channel: every change below went
through the gates on its way to this stable release.

Thank you [@hedon77](https://github.com/hedon77) for twelve of the fourteen
(#496, #498, #499, #500, #502 through #509),
[@A-Baer](https://github.com/A-Baer) for #501 and
[@gkkrlmz](https://github.com/gkkrlmz) for #497.

### Added

- **Bank payment reconciliation (add-on).** A new add-on under **Setup →
  Modules**, off until it is switched on, which reads a bank mailbox over IMAP,
  parses the notification e-mails — Nest Bank's signed HTML format to begin
  with — and proposes the open invoices an incoming PLN transfer could pay. Each
  proposal is scored out of 90 on three things: the invoice number in the
  reference, the amount against the balance, and the payer against the client.
  What happens next is the mode: **test** books nothing and only shows what it
  would have done, **semi-automatic** waits for an operator to approve each
  match, and **automatic** books a transfer by itself only when all three agree,
  the amount equals the balance to the penny, it is the single candidate, and
  the bank's posting window is open. Staff can be notified by e-mail when
  matches are waiting. Every booking goes through the same `PaymentService` the
  payment pages use, with the invoice row locked, the balance checked against
  the one the proposal was made on, and the transfer's own reference as the
  payment reference, so the same transfer cannot pay twice. The add-on brings
  eight tables of its own, created when it is switched on (#502).
- **A transfer can be assigned by hand, and the payer is remembered.** A
  transfer whose reference carries no invoice number could only be rejected.
  An operator can now search the open invoices, assign one, and the add-on
  writes a proposal for the ordinary review-and-approve path rather than booking
  by itself. After a manually booked payment the payer's name is remembered
  against that client, so the next transfer from them is proposed; **Learned
  payers** lists the mappings with a remove button, and
  `pnlcs:bank-payments:rematch` recomputes candidates for transfers still
  waiting (#509).
- **The KSeF screen shows the invoices the registry holds.** Sales and cost
  invoices are imported from KSeF, not only the ones we sent: metadata is
  fetched in ranges of at most three months, an imported invoice can be
  previewed and its XML downloaded, and only an invoice issued by someone else
  counts as a cost. The scheduled import is optional and labelled as such
  (#504).
- **An add-on publishes its links into the admin menus.** `AdminMenuProvider`
  with an `AdminMenuRegistry` behind it: an add-on names a location — clients,
  orders, billing, support, utilities or extensions — and a route, and PNLCS
  builds the URL, checks the route exists and the acting admin has the
  permission, and renders it in that menu. No core layout edit for a new
  add-on, and a malformed entry or a missing route is logged and skipped rather
  than breaking the navigation (#505, #508).
- **A phone number can be verified on WhatsApp.** Where it is configured, the
  customer opens WhatsApp and sends us a short code rather than waiting for an
  SMS: the account's security page shows the code and the number to send it to,
  then notices by itself that it arrived. The SMS route is unchanged and is
  hidden when no gateway can send (#497).
- **The timezone is picked from a list.** A grouped selector instead of a typed
  identifier, and the two switches that had drifted onto the wrong settings tab
  are where they belong (#503).
- **A customer can sort their services and domains** by name or by due date
  (#498).
- **Staff can raise an invoice from a client's invoices tab**, instead of
  starting from the invoice list and finding the client again (#506).
- **A ticket page says where it sits**, with a breadcrumb back to the ticket
  list (#499).

### Changed

- **Every outgoing subject carries the company name.** A customer with several
  providers sees whose message it is in the inbox list. A white-label
  installation uses the name configured for the brand, which is what the
  customer-facing site carries (#496).
- **The line unit is shown and editable.** The unit column appeared on the VAT
  table but was dropped from an untaxed invoice entirely, and it could only
  ever be set when the invoice was written: the edit screen silently discarded
  it. It is now a field on the invoice screen, printed on an untaxed invoice
  when a line uses one, and it is what KSeF receives as `P_8A` instead of the
  default "szt." for everything typed by hand (#507).
- **Security updates for every advisory in the dependency lock.** Sixty-one
  advisories across thirteen packages, none of them our own code: the versions
  moved inside the constraints already declared — Laravel 13.2 to 13.44,
  Symfony 8.0 to 8.1 — and `composer audit` reports none (#501).

### Fixed

- **A bank booking cannot exceed the money the transfer brought.** The operator
  sets the amount, and more than the invoice balance is deliberate: it leaves
  the customer a credit. More than the transfer carried is money that never
  arrived, and nothing checked for it — 2,000.00 typed against a 1,234.87
  transfer was booked in full, and two bookings of 1,000.00 from one transfer
  both went through. The limit is now what is left of that transfer, so
  splitting one across several invoices still works.
- **An IPv6 server address is written into the URL in brackets**, so a module
  can reach a server on an IPv6 address at all (#501).
- **The one-click unsubscribe is exempt from the CSRF check again.** The route
  excluded the subclass rather than the middleware itself, so a mail provider
  acting on `List-Unsubscribe-Post` received a 419 and the customer stayed
  subscribed (#501).
- **A task with a daily window is judged by that window**, not by the batch it
  happened to run in: domain sync no longer reports a domain as lapsed because
  the batch had not reached it yet (#500).
- **`forceRootUrl()` is replaced by `useOrigin()`**, which is what the
  framework offers now (#501).
- **Only a third-party invoice is treated as a cost** in the KSeF import, so
  our own sales invoices stop appearing as costs (#504).
- **The KSeF navigation entry is named KSeF**, and its screen carries an icon
  rather than the menu doing so (#504, #508).

### Database changes

- One table, added: `ksef_imported_invoices`, for the sales and cost invoices
  read from the registry. Additive, safe to run twice, with a working `down()`.
- The bank payments add-on brings eight tables of its own —
  `bank_mailboxes`, `bank_messages`, `bank_transactions`, `bank_sync_logs`,
  `bank_matches`, `bank_imports`, `bank_payer_profiles` and a column added to
  `bank_transactions`. **They are created when the add-on is switched on, not by
  this update**, and are left in place when it is switched off, so nothing is
  added to an installation that does not use it.
- No existing data is changed by this release.

### For operators

- `pnlcs:bank-payments:sync` reads the configured mailboxes and is scheduled by
  the add-on while it is active; `pnlcs:bank-payments:rematch` recomputes
  candidates for transfers still waiting, with `--transaction=` for one of them
  and `--limit=` for a sweep. Both do nothing while the add-on is inactive.
- The bank payments add-on starts in **test** mode. It books nothing until the
  mode is changed, which is the intended way to watch what it would have done
  for a few days first.

### For theme and module authors

- **`App\Contracts\AdminMenuProvider` is how an add-on publishes a link.** An
  entry names `location` (`clients`, `orders`, `billing`, `support`,
  `utilities`, `extensions`), a `label`, and either a `route` with optional
  `parameters` or a ready `url`; `permission` and `order` are optional. The
  entry has no icon: the navigation prints the label, and an add-on that wants
  an icon puts it on its own page heading. `App\Services\AdminMenuRegistry`
  collects the entries, `App\Enums\AdminMenuLocation` names the locations, and
  `docs/developer/modules.md` has a worked example.
- **An add-on that implements `AdminMenuProvider` is represented only by
  `adminMenu()`.** `sidebar()` remains for add-ons that do not implement the
  contract and is shown in **Extensions** as before, so a link cannot appear in
  both places. An add-on that fills both now shows only the published entry.
- `AddonManager::getAdminMenuItems()` returns the entries grouped by location.
  The `MENU_LOCATIONS` constant it carried for one release is gone, and the
  admin layout no longer receives an `addonMenuItems` variable; both were
  internal to the two releases that introduced them.
- An invoice line's `unit` is validated and saved by the invoice item update
  endpoint (`items.*.unit` on creation was already accepted), and it reaches
  the PDF and the KSeF XML.

### Views a theme may override that changed

A theme that ships its own copy of these keeps working and simply will not show
what was added to them:

- `client/services/index.blade.php` and `client/domains/index.blade.php` — the
  sort controls.
- `client/tickets/show.blade.php` — the breadcrumb.
- `client/account/security.blade.php` — the WhatsApp verification block, and
  the SMS button is hidden when no gateway can send. The view now receives
  `$smsVerifyAvailable` and `$whatsappVerify`.
- `client/layouts/app.blade.php` — the breadcrumb's own styles.

## 1.32.1 — 2026-11-25

A patch release: four reviewed changes, every one of them corrective, no
migration, no new setting and nothing new to configure. A printed billing
period now ends on the last day it pays for, the line table on the PDF gives
the product name the width it needs, an add-on follows its service when staff
move the renewal date, and the English domain wording on invoices issued
before 1.32.0 can be translated.

Thank you [@hedon77](https://github.com/hedon77) for all four (#491, #492,
#493, #494).

### Fixed

- **A printed billing period ends on the last day it pays for.** The
  generators work with a half-open period — the end is the next due date, the
  first day the invoice does not cover — and it was printed as it came, so a
  monthly renewal from 1 December read `2026/12/01 - 2027/01/01`. The customer
  reads that as a day they have not been billed for, and for a monthly service
  the period visibly crosses into the next month. It now reads
  `2026/12/01 - 2026/12/31`. Every line built by the shared formatter is
  affected: hosting renewals, the first invoice for an ordered service,
  add-ons, domain registrations and domain renewals. A term that ends on a
  month boundary keeps the last day of the paid month (`2027/01/31` monthly
  becomes `2027/01/31 - 2027/02/27`, because the next due date is 28
  February). The due dates, the terms, the renewal dates and the proration are
  untouched, and invoices already issued keep their text.
- **A period of a single day prints as that day**, instead of a range running
  backwards. An add-on written before add-ons recorded a first-invoice date can
  carry its issue date and its renewal date on the same day, and it is still
  described whenever its open invoice is read.
- **The line table on the PDF gives the product name the room.** Nine fixed
  columns at 29% for the name left a product wrapping over four lines while the
  unit column sat empty — most invoices carry no unit at all. The unit column
  is left out when no line uses one and its width goes to the name, the type
  scale is a little smaller, an amount no longer wraps mid-number, and the part
  of a generated description after the first em dash — the domain and the
  period — goes on a second, smaller line so the product is what the eye lands
  on. A description typed by hand, with no em dash in it, is printed exactly as
  it was typed.
- **An add-on follows its service when staff move the renewal date.** An add-on
  copies its service's renewal date when it is bought, and once its first
  invoice exists the edit screen locks the field to the service's date — so a
  later change on the service left the add-on behind, and a service renewing on
  6 December kept add-ons billed on 1 December. Changing the date, on the admin
  form or through `updateclientproduct`, now moves every add-on that has not
  ended. A renewal does not: each add-on advances through its own invoice line
  and would otherwise move twice. Amounts, first-invoice dates and issued
  invoices are untouched.
- **The English domain wording on older invoices can be translated.** 1.32.0
  writes domain lines in the customer's language; lines issued before it still
  read "Domain Registration: example.test — 1 Year(s)" on a document
  translated everywhere else.

### Database changes

None.

### For operators

Two commands, both run by hand, both with a `--dry-run`, both documented under
*Running a command by hand* in [Scheduled
Commands](https://docs.pnlcs.com/reference/scheduled-commands/):

- `pnlcs:translate-domain-lines` rewrites the label, the year count and the
  WHOIS privacy note on legacy domain lines in the language of the document,
  and changes nothing else on the line — not the domain, the period, the
  amount or the number. Open invoices only unless `--include-paid` is given,
  which is deliberately explicit because a settled invoice is a historical
  document.
- `pnlcs:sync-addon-due-dates` repairs add-ons whose renewal date drifted from
  their service's before this release, naming each row it would change.

### For theme and module authors

- `App\Services\AddonService::syncDueWithService($service)` sets every add-on
  that has not ended to the service's renewal date and answers how many it
  moved. Anything that changes a service's `next_due_date` deliberately — as
  opposed to a renewal, which advances each add-on through its own invoice
  line — should call it.
- `App\Services\InvoicePdfService::itemsTableStyle()` takes an optional
  `bool $hasUnit`, and `itemDescriptionHtml(InvoiceItem $item)` is new: it
  splits a generated description at the first em dash and wraps the halves in
  `.item-name` and `.item-meta`. A custom invoice template that styles the
  `{items}` table may want those two classes.

## 1.32.0 — 2026-11-24

A stable release, offered to every installation. Five reviewed changes, all of
them about work staff do by hand every day: the nightly domain sync no longer
walks every domain in one burst at three in the morning, the registrar select
on a domain offers only the registrars the installation has switched on, an
operator decides what a recurring invoice line says about the period it pays
for — and domain lines are written in the customer's language for the first
time — the billing fields on a client page can be copied one at a time, and a
client can be found by a domain rather than by remembering whose it is. No
migration.

Thank you [@hedon77](https://github.com/hedon77) for all five (#486, #487,
#488, #489, #490).

Nothing here had time on the beta channel; it goes out as it was reviewed,
through the same gates.

### Added

- **The operator chooses what a recurring invoice line says about its period.**
  A line could carry the billing cycle, the date range it pays for, or both,
  and which one it carried depended on which generator wrote it: a renewal
  wrote both, a new order's service line only the range, a domain line neither.
  **Invoice line period description** (Settings → General) now decides — cycle,
  date range, or both, which is the default — and one service builds every
  line, so a renewal, an add-on, a domain registration and a domain renewal
  cannot drift apart. Invoices already issued keep the text they were issued
  with.
- **Domain lines are written in the customer's language.** "Domain Renewal:
  example.com (1y)" was English on every invoice, whatever language the
  document was in. It is now a translated sentence with the term and, in the
  modes that show it, the period: "Domain renewal: example.com (1 year) —
  2026/11/24 - 2027/11/24".
- **The billing fields on a client page can be copied one at a time.** Copying
  a tax id, a PESEL, a phone number or an address meant selecting it by hand,
  or taking the whole block out of a read-only textarea that sat on the page
  for that one purpose. Each field now has a copy icon, the whole block is
  still one button, and the textarea is gone. The verified-email line is
  marked like the other active badges.
- **A client can be found by a domain, and the client list shows which.** Staff
  are given a domain, not a name: a ticket says the site is down, a question
  names the invoice's domain. The search now also matches a hosting service's
  domain and a domain billing record — on the admin screens and on the
  `getclients` endpoint, which answers from the same search — and the list has
  a column with the first two domains and a +N for the rest. Both relations are
  loaded in one query, so the list does not fan out into a query per row.
- **Two settings for the nightly domain sync**, on the general settings screen:
  **Domains per sync run** (100 by default, 1–1000) and **Delay between domains**
  (500 ms by default, 0–10000).

### Changed

- **The nightly domain sync runs in paced batches.** One run at 03:00 walked
  every domain the installation had and called the registrar for each with
  nothing in between, which is how an account gets rate-limited or blocked. It
  now takes a batch, the longest-unchecked domains first, skips a domain
  checked within the last 23 hours, pauses between registrar calls, and the
  schedule runs it every fifteen minutes between 03:00 and 06:00 without
  overlapping. At the defaults that is up to 1300 domains a night; an
  installation with more raises the batch, and nothing is forgotten in the
  meantime because the oldest check is always taken first. Only registrars that
  can sync are batched, so manual domains no longer take a slot they can never
  use, and `--domain` still ignores both the batch and the 23-hour window.
  Moving a lapsed domain into grace, redemption or expired is **not** part of
  the batch: it reads the TLD's periods and writes a status, it calls no
  registrar, and it runs over every domain past its expiry on every run.
- **A new order's service line reads like a renewal line.** It used to put the
  period in the parenthesis and leave the cycle out; both now follow the
  setting above, so the first invoice and every renewal after it are worded the
  same way.
- **The income-by-product report lists domain lines more finely.** That report
  has no product to group a domain line by, so it groups by the line's text.
  Lines written from now on carry the period, which means a domain appears
  once per renewal rather than once overall. The revenue it reports is
  unchanged; only the number of rows is.

### Fixed

- **The registrar select on a domain offers only the registrars the
  installation has switched on.** It listed every module shipped, whether the
  operator had given it credentials or not, so a domain could be moved to a
  registrar with nothing behind it. The domain list's filter and the client's
  add-domain form were already active-only; this was the last place that was
  not. A domain whose registrar has since been switched off keeps that one
  value, marked inactive, so opening the page and pressing Save does not move
  the domain to whichever active registrar sorted first.
- **A copy that did not happen no longer says "Copied".** The clipboard
  fallback reported success either way: `execCommand` answers false when the
  browser refuses it rather than throwing. A refused copy now shows a cross and
  says so.
- **The RDAP hint stops calling the domain sync daily**, and says that the cap
  it describes is per batch — an operator who read "100 in one run" as "100 a
  night" would now get up to thirteen times that.

### Database changes

None.

### For theme and module authors

- `App\Services\InvoiceLineDescription` builds the wording of a recurring
  invoice line: `service()`, `addon()`, `domainRenewal()` and
  `domainRegistration()`, with `mode()` answering the setting
  (`cycle`, `period` or `cycle_and_period`). Anything that wrote its own
  renewal wording should use it, or the lines it writes will be the only ones
  that ignore the operator's choice.
- `App\Services\AddonService::describe()` takes two further optional arguments,
  the period start and end, and behaves as before without them.
- `App\Models\Client::knownDomains()` gives the domains a client is known by,
  from its services and its domain records, de-duplicated.
  `Client::scopeSearch()` matches those too — including through the public
  `getclients` endpoint.
- `pnlcs:domain-sync` honours `DomainSyncBatchSize` and `DomainSyncDelayMs`,
  and only batches registrars that implement `SyncsDomainData`. A domain
  checked within the last 23 hours is skipped unless `--domain` names it.
- A new Blade component, `<x-copy-value :value="…" />`, renders a copy icon for
  a value and nothing at all for an empty one.
- New texts a theme may use or override: `client.invoices.domain_renewal_line`,
  `client.invoices.domain_registration_line`,
  `client.invoices.domain_transfer_line`, `client.invoices.domain_years`,
  `common.actions.copy_failed`, and the `admin.settings.invoice_line_period_*`
  family.

### Views a theme may override that changed

- `admin/clients/show` — the copy icons, the billing copy button (the read-only
  textarea it used is gone) and the verified-email badge.
- `admin/clients/index` — the domains column.
- `admin/domains/show` — the registrar select now renders value and label
  separately, so an inactive registrar can be marked.
- `admin/settings/general` — the invoice line period choice and the two domain
  sync fields.
- `components/copy-value` — new.

### For anyone running the test suite

- The hardcoded-text scanner reads a tag whose attribute value contains `>`.
  A Blade component is written `<x-copy-value :value="$client->full_name" />`,
  and the matcher used to stop at the `>` inside `$client->full_name`, leaving
  `full_name" />` behind as text a visitor reads. Raw PHP blocks are now
  stripped on their own, having been swallowed by accident through the same
  `>`. The total it counts across all views falls from 168 to 147 with no
  file's budget raised; that difference was the scanner reading its own blind
  spots.

## 1.31.0 — 2026-11-23

A stable release, offered to every installation. Twelve reviewed changes, and
the four that matter most are about documents and what they are worth later: a
VAT invoice now keeps the seller that issued it instead of being rewritten by
every later change to the company details, and it survives the deletion of the
customer's account; an extra added to a running service is charged for the days
that service is already paid for, instead of a full cycle whatever is left of
it, and can be corrected, suspended or removed afterwards; availability is
asked of the registry over RDAP, so a free .dev, .eu or .at is no longer
offered as unavailable; and a nightly domain sync is recorded even on a night
when the registry has nothing new to say.

Thank you [@hedon77](https://github.com/hedon77) for seven (#473, #474, #479,
#481, #482, #484, #485), [@ertugrulkeyvan](https://github.com/ertugrulkeyvan)
for four (#475, #476, #477, #480) and
[@murshed](https://github.com/murshed) for #478, and thank you
[@Wolfcom](https://github.com/Wolfcom) for the report behind #480 (#472).

Two migrations, both additive; see *Database changes*. Nothing here had time on
the beta channel; it goes out as it was reviewed, through the same gates.

### Added

- **An invoice keeps the seller that issued it.** The buyer and the money were
  already frozen when a document was raised; the seller block — company name
  and legal name, address, tax office and tax id, phone, email, website, the
  logo and the bank accounts printed under the totals — was still read live at
  print time. Editing the company details therefore rewrote every invoice ever
  issued, including ones already filed with a tax authority. All of it is now
  copied onto the invoice when it is issued (a draft is stamped when it is
  published, not when it was started), and the logo is copied as a file so
  replacing the shop logo does not reach into the past. Invoices issued before
  this release keep printing from the live settings exactly as they do today.
- **A document outlives the account.** Deleting a customer for good used to
  take their invoices with them, because the foreign key cascaded. The
  documents stay, with the buyer snapshot that is already on them; only the
  link to the account is cleared.
- **An extra on a running service is charged for the period that is left.**
  Adding a yearly extra a month before renewal charged twelve months for one.
  The first invoice now covers the remaining days of the paid period —
  remaining days divided by the cycle's length, so a service prepaid for two
  years buys two years of the extra — and the renewal that follows is the full
  price on the service's own renewal date. The first invoice says what it
  covered.
- **An extra can be corrected before it is sold, and managed after.** An extra
  added by an operator is a draft order first: the price and the notes can be
  changed, and accepting it is what raises the invoice. On the service screen
  an extra can be edited, suspended, resumed or deleted; an unpaid extra's
  invoice line follows a price change, and one whose invoice has been paid is
  cancelled rather than deleted, so the document keeps pointing at a row that
  still exists. Ending a service ends its extras the way it ended — terminated
  or cancelled.
- **Availability is asked of the registry over RDAP** (RFC 9082/9083) before
  port-43 WHOIS, using the server IANA's bootstrap file names for the
  extension. RDAP answers with a status code instead of free text, which
  matters because several gTLD registries have switched WHOIS off and others
  word a free name their own way. A WHOIS answer PNLCS does not recognise is
  now "not checked" instead of "taken", so a free name is never offered as
  unavailable; and `.at`, `.be`, `.dk`, `.ie`, `.it`, `.lu`, `.ro`, `.se` and
  `.sk` are in the WHOIS table for the registries that run no RDAP.
- **Every country in the list has its dialling prefix.** The phone prefix
  selector carried 66 of the 249 countries, so a customer from Bangladesh,
  Nigeria or Saudi Arabia had nothing to pick. All 250 are there now, Kosovo
  (XK) included — it was missing from the country list as well.
- **A domain's next payment date can be edited** from the domain screen, the
  way a service's can.
- **`pnlcs:translate-invoice-cycles`**, run by hand once after updating, writes
  the billing cycle in the language of the document on invoice lines that were
  written before this release. It touches open invoices only — unpaid, overdue
  and draft — and has a `--dry-run`.

### Fixed

- **A Plesk subscription owned by a reseller is no longer deleted as a
  customer.** Terminating a service asked `DELETE /clients/{id}` with an owner
  id taken from the subscription, without checking that the owner was a
  customer. On a server where subscriptions belong to resellers, that deleted
  the reseller and every other subscription under it. Linking now records an
  owner only when it is a customer, both removal paths are guarded, and a
  password change on a subscription with no customer behind it changes the FTP
  password instead.
- **A refused link leaves no service behind.** The service row was written
  before the link was attempted, so a link Plesk refused left a service with no
  account on the server — and the next attempt failed on the row rather than on
  the server. The link now runs in a transaction and the form comes back with
  what was typed.
- **An unpaid invoice no longer tells the customer it was paid.** The customer's
  invoice page printed "Paid via …" whenever a payment method was recorded, and
  a generated proforma now always records one. A paid document says "Paid via",
  every other one says "Payment method".
- **A generated proforma records the payment method** the customer will pay
  with, instead of leaving the field empty for the operator to guess at. What
  gets collected is unaffected: automatic charging does not read that column.
- **The invoice numbering page previews the VAT series and the proforma series
  separately.** Both boxes showed the proforma series, so an operator checking
  the VAT format saw the wrong number.
- **An invoice line names the billing cycle in the customer's language.** A
  document translated everywhere else kept one English word in the middle of
  each line.
- **A nightly domain sync is recorded whether or not it changed anything.** The
  03:00 run wrote only the fields the registry disagreed with, so the domain
  screen said "Last sync: none" for every domain on a quiet night. Every check
  of a registrar that can sync is now stamped: `ok` when it answered, `error`
  when it threw, failed, or had no credentials filled in. A dry run writes
  nothing, and a manual registrar is left unstamped because there is no
  registry behind it.
- **The account-linking and Panelica licence texts say what the code does.**
- **The seller's NIP in a KSeF submission is the one the session authenticates
  with**, not a tax id read from the general settings. The number in `Podmiot1`
  identifies the issuer of the document, and one written in another form — with
  the `PL` prefix, with dashes, or simply different — would have made every
  submission identify a taxpayer the session is not.
- **A document whose customer was deleted for good can still be worked on.**
  Touching one of its lines recalculated the totals, which read the customer's
  tax exemption and died on an account that is no longer there.
- **The add-on errors have texts.** Five of them asked for keys that did not
  exist, so an operator who tried to suspend an unpaid extra, resume an active
  one, edit an ended one or delete one with a paid invoice was shown the raw
  key. Turkish and German were filled in for all 43 of the new texts.
- **The delete question on the add-on list uses the panel's own dialog**, not
  the browser's, like every other question in the admin area.
- **A missing value shows a dash.** Fourteen places wrote `&mdash;` inside an
  escaped echo, so the KSeF list, the invoice screen, four config tables and
  the order screen printed the five characters `&mdash;` on every row with an
  empty value.

### Database changes

Two migrations. Both are additive, both have a working `down()`, and both are
safe to run twice.

- `invoices` gains fifteen nullable `seller_*` columns and
  `seller_snapshot_at`. Nothing is backfilled: an invoice issued before this
  release has no snapshot and keeps printing from the live settings, the same
  fallback the buyer snapshot has always used.
- `invoices.client_id` and `invoice_items.client_id` become nullable, and their
  foreign keys change from "delete the rows with the customer" to "clear the
  link". This is the part that takes time, and it is the foreign key rather
  than the column: measured on MySQL 8.4, with 200,000 invoice rows, adding the
  fifteen columns took 0.03 s, widening `client_id` 1.3 s and putting the
  foreign key back 14 s; with 600,000 rows, 0.02 s, 3.1 s and 40 s. Each table
  is done in turn and `invoice_items` carries several rows per invoice, so
  budget for it accordingly. The updater is in maintenance mode while it runs.
- `service_addons` gains `prorated`, `proration_days`, `proration_cycle_days`
  and `first_invoice_date`, each behind a check for the column, all nullable or
  defaulted.

### For theme and module authors

- `App\Models\Invoice::sellerDetails()` is the seller block as the renderer
  wants it, `::sellerBankAccounts()` the accounts printed on that document,
  `::sellerLogoFile()` the logo file it points at, and `::seller($field)` one
  field — each answering from the snapshot, or from the live settings for an
  invoice issued before snapshots existed. `::sellerSnapshotFrom($company,
  $accounts)` builds what is frozen. A custom invoice template that read the
  settings itself should read these instead, or it will keep rewriting the
  past.
- `App\Models\Invoice::displayPaymentMethod()` is the method to show for a
  document, falling back to the customer's own, and
  `App\Models\Client::billingPaymentMethod()` is that fallback.
- `App\Services\RdapAvailability` asks a registry over RDAP: `check($domain)`
  answers `['available' => bool, 'checked' => true]` or `null` for "not
  answered", and `serverFor($domain)` gives the base URL from IANA's bootstrap
  file. `App\Services\WhoisLookup::read($domain, $response)` reads a port-43
  answer, and the socket call now sits alone in a `protected ask()` a test can
  replace.
- `App\Services\DomainAvailability::WHOIS_SERVERS` has changed: the entries for
  TLDs whose registries no longer run port-43 WHOIS are gone — four of them
  pointed at hosts that no longer resolve at all — and nine country registries
  are new. A module reading the map directly sees a different list; RDAP
  answers for what left it.
- `App\Services\AddonService::purchaseForService($service, $addon)` no longer
  takes a cycle: an extra follows the cycle of the service it hangs off.
  `::draftForService()`, `::accept()`, `::quoteFor()`, `::updateDetails()`,
  `::suspend()`, `::resume()` and `::delete()` are new.
  `::lineItem($addon, ?float $amount, bool $firstPeriod)` and
  `::describe($addon, ?string $name, ?string $suffix)` gained optional
  parameters and behave as before without them.
- `App\Models\ServiceAddon` has two new statuses, `draft` and `suspended`, and
  with them `isDraft()`, `isPending()`, `isSuspended()`, `isEnded()`,
  `isProrated()`, `firstPeriodAmount()`, `invoiceLines()`, `hasInvoiceLines()`,
  `hasBlockingInvoiceLines()` and an `order()` relation. Anything that lists
  extras by status should know the two new ones.
  `App\Models\Order::addons()` is the other side of that relation.
- `App\Services\BillingCycleHelper::rewind($from, $cycle)` is the inverse of
  `advance()`: the start of the paid period that ends at a date.
- `cycle_label($cycle, ?string $locale = null)` takes the language to write the
  cycle in; without it, nothing changes.
- `App\Support\Countries::PHONE_PREFIXES` covers all 250 codes, and `XK` is in
  `::all()`.
- A registrar module that implements `SyncsDomainData` now has every nightly
  check recorded on the domain (`last_sync_at`, `last_sync_status`), including
  the ones it answers with no changes and the ones it refuses.

### Views a theme may override that changed

- `client/invoices/show` — the payment-method line, which now says whether the
  document was paid.
- `client/services/show` — the list of extras, the first-payment line on an
  extra that will be prorated, and the extras offered only while the service is
  active.

### For anyone running the test suite

- A new test refuses an HTML entity inside a `{{ }}` echo, which Blade escapes
  and the page then prints as text. An entity is still fine in plain HTML and
  inside `{!! !!}`.

## 1.30.0 — 2026-11-18

A stable release, offered to every installation. Thirteen reviewed changes:
domain registrations and transfers stop sending the registry things that were
never true (a placeholder registrant, a placeholder nameserver, a customer id
where a contact id belongs), a transfer no longer demands an EPP code for an
extension whose registry does not use one, a shop that charges no tax can
print the line its law asks for, and the sign-in pages, the invoice screens
and the admin's own messages say what they should. No migration.

Thank you [@ertugrulkeyvan](https://github.com/ertugrulkeyvan) for all thirteen
(#459, #460, #461, #462, #463, #464, #465, #466, #467, #468, #469, #470, #471),
and thank you [@niosme](https://github.com/niosme) for the nine reports behind
them (#450, #451, #452, #453, #454, #455, #456, #457, #458) and
[@Wolfcom](https://github.com/Wolfcom) for #449.

Nothing here had time on the beta channel; it goes out as it was reviewed,
through the same gates.

### Added

- **A transfer asks for an EPP/auth code only where the extension needs one.**
  Some registries move a name without one — a .uk transfer is approved with the
  gaining registrar's IPS tag instead. Every transfer demanded a code all the
  same, in the cart, on the transfer page and in the order step, so a .uk
  transfer could not be ordered and had to be started by hand. The flag that
  says so, `epp_code` on the extension's pricing row, has been in the database
  since the first release and was read by nothing; it is now on the extension
  form and decides whether the code is required. Every existing extension keeps
  asking for one, as before, until an operator clears the box.
- **A notice on documents that carry no tax**, written once on the tax page.
  A business under a small-business VAT exemption — Austria's § 6 Abs. 1 Z 27
  UStG 1994, Germany's § 19 UStG — charges no VAT and must say why on its
  invoices. PNLCS could already stop charging tax; saying why meant editing
  views. The line is printed on an invoice that carries no tax (the PDF, the
  built-in template, the customer's invoice page) and in the cart when no tax
  is added, and on nothing that does carry tax. Empty by default, so a shop
  that charges tax sees no change.

### Fixed

- **A ResellerClub transfer pointed the domain's DNS at example.com.** The
  transfer call sent `ns1.example.com` and `ns2.example.com` as the
  nameservers, so a name transferred in answered from nowhere until somebody
  noticed; it also sent none of what the API requires (the customer, the four
  contact ids, auto-renew), and read the default contacts with a GET from a key
  the API does not answer with — falling back to the customer id, which is
  never a contact id. Transfers and registrations now send what ResellerClub's
  API asks for, keep the nameservers the domain already has when we have none
  of our own, and refuse rather than invent: no contact, no registration.
- **Every lookup of a ResellerClub domain failed with "order not found".** The
  API answers `domains/orderid.json` with the order id as a bare integer, not
  as JSON; the method that reads it is declared to return an array, so the
  answer raised a type error that the module's own error handling turned into
  "order not found". Renewals, nameserver changes, the registrar lock and the
  EPP code all went that way. The nameservers are read as a list now as well,
  from the `ns1`, `ns2`, … keys the API actually sends.
- **A registration no longer invents the registrant's details.** eNom,
  Namecheap, ResellerClub and Openprovider filled a missing name, address,
  city, phone or country with a placeholder — "Admin", "123 Main St",
  "Anytown", CA 90210, US, +1.5555555555 — and registered the domain under it.
  A domain registered that way belongs on paper to nobody, breaks the
  registry's accuracy rules and can cost the customer the name. The
  registration now stops before anything is sent, says which detail is
  missing, marks the domain as pending and tells the operator, so it can be
  retried once the customer's profile is complete.
- **The admin's Sync button moved a due date billing had set.** It wrote the
  next due date 14 days before every expiry date it read from the registrar,
  overruling a due date set apart on purpose; the nightly `domains:sync` has
  moved a due date only while it was still following the expiry since 1.28.0.
  Both now read the same rule from one place.
- **A transfer that was started showed as a live domain.** Most registrar
  modules record the pending transfer on the domain themselves; the order step
  then overwrote it with "active", so the panel said a name had moved while the
  losing registrar still had days to release it. A status a module records or
  returns is kept; a module that says nothing about it still leaves the domain
  active.
- **The customer coming back from a payment read a translation key.** The
  invoice page answered `messages.iyzico.paid`, `.failed` and
  `.invoice_missing` — three keys that existed in no language file — to a
  customer returning from any gateway. They are sentences now, in all nine
  shipped languages, and no longer carry one gateway's name.
- **A refund showed as "+0.00" in an invoice's payment history**, because the
  row was read for money coming in; a refund's money is in the column going
  out. It is shown as a negative amount, and the buyer's address row on the
  same screen is labelled as an address rather than "Name".
- **An .ico favicon was refused although the form offered it.** Both uploads
  were validated with a rule that has no ICO at all and no SVG unless it is
  asked for, so the most common favicon kind could not be uploaded while the
  form said "PNG, ICO, SVG". ICO works; SVG is no longer offered for either
  the favicon or the logo, on purpose — the file is served from the panel's own
  origin, where a script inside an SVG would run — and the stored file takes
  its extension from its content, so a PNG uploaded as `logo.html` cannot be
  served as a page.
- **The admin's report headings were white text on nothing.** Nine `--pn-*`
  CSS variables are used by the report tables, the dashboard widgets and
  several admin screens, and nothing defined them. They are defined on the
  admin pages now, following the active theme's tokens.
- **The admin sign-in pages ignored the white-label settings** and printed
  "PNLCS" in the title, the heading and the footer with a hard-coded "P" badge
  in the starter blue. They carry the shop's name, its uploaded logo, its
  favicon and its theme colour, like the client sign-in page.
- **The other client sign-in pages ignored the theme and the logo.** Register,
  forgot-password, reset-password, two-factor and invite hard-coded the starter
  blues and showed no logo, and three of them read card, border and text
  colours that were defined nowhere. All five follow the theme and show the
  logo, as the login page does.
- **Refund messages, payment rows and the activity log read in the wrong
  language.** Refunding answered the admin "Refund of 50.00 processed." in
  English whatever their language, and every refusal with it; the payment and
  refund rows kept on the customer's own records were written in English too.
  The admin's messages follow the admin's language, and text kept on a
  customer's records is written in the customer's language — their own choice,
  else the shop's default, never the language of whoever happened to be signed
  in. The activity log names an invoice by its invoice number rather than by a
  database id shown nowhere else.

### Database changes

None. The per-extension EPP flag uses the `domain_pricing.epp_code` column that
has existed since the first release, with its default of "a code is required",
so every extension behaves as it did until an operator changes it.

### For theme and module authors

- `App\Support\RegistrantContact::missing($contact)` returns the registrant
  details a registrar needs that are empty, and `::message($missing)` the
  sentence a module answers with. A registrar module that fills a missing
  detail with a placeholder should use these instead.
- `App\Services\DomainSyncChanges::between($domain, $result)` is what a
  registrar sync changes on a domain: the registry's expiry and status, and a
  due date only while it was following the expiry. The nightly command and the
  admin Sync button both read it.
- `App\Support\TaxNotice::text()`, `::forInvoice($invoice)` and
  `::forCart($totals)` give the no-tax notice, or null where tax is charged.
  The `{tax_notice}` placeholder is available to a custom invoice template; the
  three shipped templates print it under the totals. A template of your own
  does not gain it until you add it.
- `App\Models\DomainPricing::transferNeedsAuthCode($domain)` answers whether a
  transfer of that name needs an EPP code. An unknown extension needs one.
- `App\Models\Client::recordLocale()` gives the language that text kept on a
  customer's own records is written in.
- A registrar module's `register()` may now be refused before it is called, so
  a module that relied on core sending a placeholder registrant will see
  `['success' => false]` with the missing details named.

### Views a theme may override that changed

- `admin/auth/login`, `admin/auth/two-factor` — the shop's name, logo, favicon
  and theme colour, through the new `admin/auth/partials/head` and
  `admin/auth/partials/mark`.
- `client/auth/register`, `client/auth/forgot-password`,
  `client/auth/reset-password`, `client/auth/two-factor`, `client/auth/invite` —
  the theme and the logo, through the new `client/auth/partials/theme-head` and
  `client/auth/partials/brand`.
- `admin/layouts/app` — the `--pn-*` variables.
- `admin/invoices/show` — the refund row and the address label.
- `admin/settings/appearance` — the upload formats offered.
- `admin/config/tax` — the no-tax notice field.
- `admin/config/domain-pricing`, `client/domains/transfer` — the EPP flag.
- `client/cart/index`, `client/cart/checkout`, `client/invoices/show`,
  `pdf/invoice` — the no-tax notice.

## 1.29.0 — 2026-11-16

A stable release, offered to every installation. An order placed by staff now
charges the setup fee the shop charges, a "free setup" promotion code finally
waives something, and three fixes besides. No migration.

Thank you [@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#444, #445,
#446, #447) and [@vvezzola](https://github.com/vvezzola) (#448).

Nothing here had time on the beta channel; it goes out as it was reviewed,
through the same gates.

### Added

- **An order placed by staff charges the product's setup fee.** A plan sold at
  "10 a month plus 25 setup" was billed 35 when the customer ordered it and 10
  when staff placed the same order for them. The fee is a line of its own on
  the first invoice, taxed as the product is and never repeated on a renewal,
  and a box on the form — ticked by default — leaves it off for a sale where it
  was waived. It is added to a price staff set themselves too.

  The API's `AddOrder` still places an order without the fee: adding it there
  changes what existing integrations are billed, so it wants a parameter and a
  decision on the default rather than a quiet change.

### Fixed

- **A "free setup" promotion code waives the setup fee — and the cart and the
  invoice now agree about every code type.** The promotions form offers five
  types; two were worked out. The invoice gave nothing for the other three,
  while the cart treated every type but a percentage as a fixed amount of the
  code's value: a free-setup code worth 5 was quoted as 5 off and the invoice
  then charged in full. A free-setup code now waives the setup fees of the
  lines it covers, in the cart and on the invoice alike, following the code's
  own limits (particular products, billing periods, and the per-order product
  limit from 1.28.0), with the waived fee written as the same discount line any
  other code gets so its tax goes with it. A type neither side works out is
  quoted as nothing rather than as money off.

  `price_override` and `override_recurring` are still read by nothing. They are
  offered by the form and give zero on both sides; whether they should work or
  stop being offered is a decision, not a silent gap.
- **The System Health box read free space from the filesystem root**, which
  `open_basedir` hides on shared and panel-managed hosts, so it said 0 GB on a
  disk with room to spare. It reads the installation's own disk, and says N/A
  rather than 0 when even that cannot be read.
- **A Plesk panel with no customers, or no resellers, could not be listed.**
  Plesk answers an empty list with one result that is "ok" and carries nothing;
  reading it as an account stopped the whole list with
  `Attempt to read property "login" on null`. Every list read from the XML API
  now takes only the results that carry data.

  The same shape had a second effect, fixed with it: when the last subscription
  of a customer was terminated, an empty answer counted as one remaining
  subscription, so the Plesk customer was always kept with the message that
  others remained. That deletion path now works as 1.27.0 intended — an
  operator used to the customer being left behind will see it removed.
- **The README promised an IP allow-list for the admin area.** There is no such
  restriction; the allow-list that exists is per API credential, the addresses
  and ranges a key may be used from.

### For theme and module authors

- `Promotion::givesFreeSetup()` says whether a code waives the setup fee rather
  than taking something off the price.
- `HealthWidget::freeDiskGb($path)` returns the free space on a path's disk, or
  null when it cannot be read.

### Views a theme may override that changed

- `admin/orders/create` — the setup-fee box.

## 1.28.0 — 2026-11-16

A stable release, offered to every installation. A visitor can start in the
currency of their country, an operator can keep a copy of every email the shop
sends, a promotion code can be limited to so many products per order, and the
invoice number takes the width the operator wants. Four fixes besides, two of
them about dates and money that read wrong.

Thank you [@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#435, #436,
#437, #438, #440, #441, #442, #443) and [@vvezzola](https://github.com/vvezzola)
(#434), and [@syfFerdinand](https://github.com/syfFerdinand) (#432) and
[@Wolfcom](https://github.com/Wolfcom) (#439) for the two requests this release
answers.

Nothing here had time on the beta channel; it goes out as it was reviewed,
through the same gates.

### Added

- **A visitor can start in the currency of their country** (#432). A second
  switch on Setup → Currencies, off by default. The country comes from the
  header a CDN or proxy sets, else the region the browser states — no GeoIP
  database and no outside call — and it is read only when the shop has that
  currency with a rate. It is a first guess and nothing more: a choice from the
  top bar always wins, nothing is written to the session, and an account opened
  after the guess is billed in the currency the order form showed.
- **Keep a copy of outgoing email**, shop-wide (Setup → General Settings →
  Notifications) or per template. Several addresses, separated by commas or
  semicolons, refused on save if one is a typo. A password reset, an email
  verification and container access details are copied to nobody, by either
  field, as before.
- **A promotion code can limit how many products one order has discounted**
  (#439). `0` means no limit, which is every code that exists today. Of the
  products the code covers, the highest-priced are the ones discounted, the
  earlier line on a tie — so it does not depend on the order things went into
  the basket, and the invoice bills what the cart quoted. A limit cannot be set
  on a recurring code: which products were discounted is not kept from one
  invoice to the next.
- **`{num:4}` sets how many digits an invoice number is padded to**, any width
  from 1 to 9. Plain `{num}` is still six, so no existing scheme changes.
  Changing the width continues the same series, and a series that outgrows its
  width is written in full rather than cut short into a number already issued.

### Fixed

- **A renewal invoice named the wrong period.** A monthly service due on 27
  November was invoiced as `2026/10/27 - 2026/11/27` — the month the previous
  invoice had already paid for. The line now names the period being bought,
  which starts on the due date, worked out with the same call that moves the
  due date when the invoice is paid.
- **A domain's due date follows a corrected expiry while it was following it.**
  A transfer writes both dates as a guess until the registry is asked; the
  daily sync corrected the expiry and left the due date, so a domain the
  registry added no time to was invoiced months after it had expired. A due
  date billing or an operator set apart from the expiry is still never touched.
- **A Plesk server is called on the address family of its recorded IP.** Plesk
  ties an API key to the caller's address, so a hostname with an AAAA record
  was reached over IPv6 and a correct key was refused with a 401.
- **The front page showed arbitrary domain endings.** It ordered the catalogue
  by `sort_order`, which most of it shares, instead of the endings chosen in
  Admin → Settings → Domains. The front page and the domain search now read one
  resolver.

### Changed

- **Contact addresses are at pnlcs.com** (`info@`, `security@`, `conduct@`,
  `support@`), including the example addresses a fresh storefront shows until
  the operator enters their own. All four were checked against the mail server
  before this went out.
- **PNLCS is maintained by the PNLCS team**, which began at Panelica and
  integrates natively with it. The company named where a legal name belongs is
  Panelica Teknoloji ve Yazılım Tic. Ltd. Şti.
- **The README and the guides say what the code does today.** The update
  section described `git reset --hard origin/main`, which contradicted
  RELEASING.md's "no installation is ever updated from `main`"; it now follows
  `docs/install/updating.md`. Module and registrar lists corrected, stale
  limitations removed.

### Database changes

- **`promotions.max_products`** (unsigned small integer, default `0`). Additive,
  guarded, safe to run twice, with a working `down()`. `0` is no limit, so every
  existing promotion behaves exactly as before.

### For theme and module authors

- `App\Support\CountryCurrency::for()` answers a country's currency;
  `CustomerCurrency::forRegion()` is the guess itself.
- `App\Rules\EmailList` validates a comma- or semicolon-separated address list.
- `Promotion::pickLimited()` chooses which eligible lines a limited code
  discounts; the cart and the invoice both call it.
- `App\Support\ServerAddress::familyOptions()` returns the cURL options that
  keep a call on the address family of a recorded IP.
- `App\Support\DomainSuggestions` is where the promoted domain endings are
  read; `DomainSearchController::DEFAULT_SUGGESTIONS` still answers as an alias.
- `InvoiceService::NUM_PLACEHOLDER` and `NUM_DIGITS` describe the number
  placeholder.

### Views a theme may override that changed

- `sections/topbar`, `sections/footer` and `themes/flavor/views/sections/footer`
  — the example contact addresses.
- `admin/config/currencies` — the new switch.
- `admin/config/email-templates` and `admin/settings/general` — the copy-to
  fields and the invoice number hint.
- `admin/config/promotions` — the products-per-order field.

### For anyone running the test suite

- `php artisan test --parallel` works, in two passes: `--parallel
  --exclude-group=serial`, then `--group=serial` for the installer's tests,
  which share `storage/installed.lock`. About three and a half times faster on
  four processes. CONTRIBUTING has the commands.

## 1.27.0 — 2026-11-12

A stable release, offered to every installation. Plesk is managed per
subscription instead of per customer and can sell reseller accounts, a server's
existing accounts are imported in one pass, and the front page shows the domain
endings the operator chose.

Thank you [@vvezzola](https://github.com/vvezzola) (#426, #427, #428, #429,
#430, #431) and [@hedon77](https://github.com/hedon77) (#433).

Nothing here had time on the beta channel; it goes out as it was reviewed,
through the same gates.

### Added

- **Existing Plesk subscriptions can be linked to a billing service**, so a
  site already running on Plesk can be suspended, renewed and terminated from
  PNLCS. The picker on the manual add-service form lists the server's
  subscriptions with the customer or reseller that owns each one, and linking
  changes nothing on Plesk.
- **Setup → Servers → Sync accounts**: every account on a server next to the
  service that bills it, and the ones without a service imported in batches of
  up to 100. Each row opens with a guess at the client (an uploaded price list,
  else a domain or service already on record, else the owner's email), the
  product (the one sold with the account's plan) and the renewal (the price
  list, else the product's price and the next anniversary of the account's
  creation). Nothing on the server is changed. The optional price list is a CSV
  with `domain, client_id|client_email, amount, billing_cycle, next_due_date`.
- **Plesk reseller accounts can be sold and managed.** A product whose package
  is a reseller plan (listed as `Reseller: <plan>`) creates a reseller rather
  than a customer and a subscription; suspend, unsuspend, terminate, password
  and plan changes address the reseller. A reseller cannot be moved to a
  service plan, or a subscription to a reseller plan: that is a new account.
- **The sync page offers the terms the product sells**, terms of months
  included, so an account can be imported on the seven-month term its product
  is sold for.

### Changed

- **Plesk acts on the subscription a service bills for, not on its customer.**
  Suspending took every other site that customer owned down with it, and
  terminating deleted them; the Plesk customer is now removed only once nothing
  of theirs is left on the server. A service recorded before the subscription
  id was kept behaves as it did.
- **The invoice numbering lock is per database.** A MySQL named lock belongs to
  the server, so two installations on one MySQL server waited on each other's
  invoice numbering. Within one database numbering is serialised exactly as
  before.

### Fixed

- **The front page showed arbitrary domain endings.** It read the catalogue's
  `sort_order`, which most of the catalogue shares, so a different set came
  back on every request instead of the endings chosen in Admin → Settings →
  Domains. The front page and the domain search now read one resolver, so they
  cannot disagree about what is promoted.

### For theme and module authors

- A server module may offer `listAccounts()`, `listAccountDetails()`,
  `linkedPanelAccount()` and `linkAccount()`; where it does, the add-service
  form and the sync page use them. All four are optional and asked for by name,
  so a module without them behaves exactly as before.
- `App\Support\DomainSuggestions` is where the promoted endings are read;
  `DomainSearchController::DEFAULT_SUGGESTIONS` still answers, as an alias.
- `InvoiceService::numberLock()` is the lock name to use rather than the
  `NUMBER_LOCK` constant.

### Views a theme may override that changed

- `admin/config/servers` — the Sync accounts link.
- `admin/config/server-sync` — new.

### For anyone running the test suite

- `php artisan test --parallel` works: each process gets its own database copy,
  its own route cache and its own numbering lock. The installer's tests share
  `storage/installed.lock`, so they are grouped `serial` and run in a second
  pass — `--parallel --exclude-group=serial`, then `--group=serial`. About three
  and a half times faster on four processes. CONTRIBUTING has the commands.

## 1.26.0 — 2026-11-11

A stable release, offered to every installation. Staff can confirm a customer's
email address when the verification mail cannot reach them, and the currency
menu names each currency once.

Thank you [@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#424, #425),
both reported from a fresh install and from demo.pnlcs.com.

A new admin action and a new route make this a minor release rather than a
patch, although both changes read as fixes: the rule is what `main` contains,
not what the commits are called.

### Added

- **Staff can mark a customer's email address as verified.** Verification is on
  by default and holds an unverified customer at the payment step, so an
  address the mail never reaches — a mailbox that rejects us, an account staff
  opened over the phone, a new install with no mail configured yet — left the
  customer stuck with nothing for staff to press. The client page now shows the
  state of the owner's login under the email address and, while it is
  unverified, a **Mark as verified** button (`POST
  admin/clients/{client}/verify-email`, behind `edit_clients`, with a
  confirmation prompt). Only the account owner's login is touched, nothing is
  sent, nobody is signed in, and the action is written to the activity log with
  the staff member's name. An address that was already verified keeps its
  original date.

### Changed

- **The email verification switch moved to Security on the settings page**, and
  the **Other** tab is gone: it had carried no section since the tabs were
  introduced, so it showed an empty page with a Save button.
- **One rule for who owns a client account.** `Client::owner()` reads the logins
  a page has already loaded instead of asking the database again, and the client
  page asks it rather than spelling the rule out a second time.

### Fixed

- **The currency menu named each currency twice.** With "Let customers choose
  their currency" on, the menu read `USD ($  USD)`: the code, then the prefix
  and the suffix glued together, and the suffix a new installation ships with is
  the code again. It now reads `USD ($)`, `EUR (€)`, `PLN (zł)`, and a currency
  whose prefix and suffix say no more than its code gets no brackets at all.
  Amounts are untouched — `formatAmount()` still prints prefix and suffix as
  configured.

### For theme and module authors

- `Currency::symbol()` is new: the sign of a currency without its own code, for
  a label that already names the code.
- `Client::owner()` now answers from a loaded `users` relation when there is
  one. Code that called it in a loop gets fewer queries; nothing else changes.

### Views a theme may override that changed

- `sections/topbar` and `client/layouts/partials/currency-selector` — the
  currency label comes from `Currency::symbol()`.
- `admin/clients/show` — the email verification row and its button.
- `admin/settings/general` — the Other tab button is gone and the email
  verification card sits under Security.

## 1.25.1 — 2026-11-11

A stable release, offered to every installation. Everything in it had a day on
the beta channel as 1.25.1-beta.1; nothing has been added since.

Three fixes: the term grid on the Panelica Licences page follows the price
being typed rather than its first digit, a package made on that page can be
removed there, and duplicating a product keeps the terms it is sold on.

## 1.25.1-beta.1 — 2026-11-10

A beta, offered on the beta channel only. Fixes to the Panelica Licences page
that 1.25.0 shipped, and one to duplicating a product.

### Fixed

- **The term grid stopped following the price after the first digit.** Typing
  50 into the one-month box filled the other terms from the 5 that was there
  after the first keystroke and never corrected them: the script wrote only to
  boxes that were still empty, and after the first keystroke none were. It now
  remembers which boxes were typed into by hand and recomputes every other one
  on each keystroke, so the grid follows the number rather than its first
  digit. A box filled in by hand is never written to, and clearing it hands it
  back to the grid. Typing into any of the twelve boxes works the same way.
- **A package made on the page could not be removed there.** Adding one was a
  click; removing one meant leaving for the product screen to find its delete
  button. The package line carries Remove, which refuses while customers still
  hold the package and says how many services those are. It is a soft delete,
  and a customer who already holds a licence keeps it.
- **Duplicating a product dropped the terms it was sold on.** `copy()` cloned
  the pricing rows, which hold the named cycles, so a copy of a package sold
  for seven months arrived sold on nothing but its named terms.

### For theme and module authors

- `Product::heldServices()` is the one rule for whether a product may be
  deleted - how many services on it a customer still holds. The product screen
  and the licences page both ask it.

### Views a theme may override that changed

- `admin/panelica-licenses/index` — the Remove button, and the grid's script
  moved out of the page into `public/js/pnlcs-license-terms.js`.

## 1.25.0 — 2026-11-10

A stable release, offered to every installation. A product can be sold for a
term of any length from one to twelve months, and the Panelica Licences page
sells all twelve.

**What a term is.** A billing cycle used to be one of six names, and a
product's price lived in a column named after it: monthly, quarterly,
semiannually, annually, biennially, triennially. Panelica Central sells a
licence for any term of 1 to 12 months, so a partner who wanted to sell seven
had nowhere to put the price and no period to renew on. A cycle is now either
one of those names or a term of months, and its price lives in the new
`product_terms` table. Everything that reads a cycle reads the months out of
it: the price, the next due date, the period printed on the invoice, the
renewal.

**Nothing moved.** The six named cycles stay in their own columns and nothing
reads the new table for them, so every existing product, service and invoice
behaves exactly as before. The new table is empty until somebody prices a term
that has no name.

**On the licences page.** Every package now carries a box for each of the
twelve terms with what Panelica charges for it, the margin under the box, and
one typed price filling the empty ones at the same price per month. A price
below cost is saved: what to sell for is the operator's decision. Saving writes
one, three, six and twelve months to their pricing columns and the other eight
as product terms; clearing a box withdraws that term.

### Added

- **A term of 1 to 12 months is a billing period like any other.** The cart,
  the admin order screen, the shop list, the invoice period, the next due date
  and the renewal all work from the term's length. A period longer than twelve
  months is refused when a Panelica licence is ordered, as before, because
  Central cannot sell one.
- **The Panelica Licences page sells every term Central sells**, with the
  partner's cost beside each box and the margin under it.

### Changed

- **The cycles a customer may move their service to come from the product**
  rather than a list of six names, so a term the shop sells is a term they can
  move to.

### Fixed

- **The billing cycle was printed in English on every screen that showed it.**
  A Turkish or Chinese customer read "Monthly" beside their service, their
  renewal amount and their upgrade; the admin service, client and order screens
  did the same. All nine places now use the reader's own words, and a term of
  months is written as "7 months" rather than as the `7months` it is stored as.

### Database changes

- **New table `product_terms`** (product, currency, months, price, setup fee).
  Additive, created empty, safe to run twice, and dropped by its own `down()`.
  No existing row is read, written or moved.

### For theme and module authors

- `App\Services\BillingCycleHelper::months($cycle)` is the one place that says
  how long a cycle is, for both spellings, and returns null for anything that
  is not a cycle; `cycleForMonths($months)` gives the cycle to store for a
  length; `rule()` is the validation rule for a cycle. A server module that
  mapped cycle names to months should ask these instead.
- `Product::pricedCycles()` now includes terms of months, shortest first. Code
  that listed the six names itself will not see them.
- `cycle_label($cycle)` is the helper that prints a cycle in the reader's
  language, beside `status_label()`.

### Views a theme may override that changed

- `client/services/show`, `client/home`, `client/services/upgrade` — the cycle
  is printed through `cycle_label()`.
- `admin/services/show`, `admin/clients/show`, `admin/orders/show` — the same.
- `admin/panelica-licenses/index` and the new `admin/panelica-licenses/terms` —
  the twelve term boxes.

## 1.24.0 — 2026-11-10

A stable release, offered to every installation. The Panelica Licences page is
tidied: a plan is a row again, and the price boxes open when they are needed.

The page asked for everything at once. Each plan showed four cost figures, two
list prices, a price form per package with four boxes standing open, another
form with five more boxes for creating a package, and up to four margin badges
— around a dozen inputs and badges for one plan. It now shows the month and
the year a plan costs, with the three- and six-month figures in the cell's
tooltip, and one line per package: its name, what it earns, and its prices a
click away. Creating another package is a click too. Nothing was taken away:
every box, every figure and every margin is still there, one step further in.

Nothing else in the panel changes, and no migration runs.

### Changed

- **The Panelica Licences plan table is a table again.** The margin column was
  dropped and the margin now sits beside the package it belongs to; a package
  sold only by the year used to show no margin at all and now shows its yearly
  one. The four price boxes of a package, and the form that creates another
  package, open on a click instead of standing open under every plan, and the
  boxes are labelled with the term rather than relying on a placeholder.

### Fixed

- **Price boxes were labelled in English on a Spanish, Italian, Russian or
  Ukrainian panel.** Those four language files never received the six strings
  the terms are named with — Save, 3 months, 6 months, the two per-term prices
  and the product name label — so the page fell back to English for them. The
  translation coverage test only reads English, which is why nothing failed.

### Views a theme may override that changed

- `admin/panelica-licenses/index` — the plan table's markup and its columns.

## 1.23.0 — 2026-11-10

A stable release, offered to every installation. The Panelica Licences page
stops being a first-run screen: it manages the packages a plan sells, and it
sells the terms PNLCS can bill — one, three, six and twelve months — rather
than only a month or a year.

**What changes on that page.** A plan can now sell more than one package, so a
monthly package and a three-month one can sit side by side; the create form no
longer disappears once the first package exists. Every package carries its four
price boxes with what it sells for today, saved from the page itself, and
clearing a box withdraws that term. The partner's cost is shown per term —
months at the monthly price, as Central charges them, a year at the yearly price
— with the margin badge beside each.

Nothing else in the panel changes, and no migration runs.

### Added

- **The Panelica Licences page manages the packages, not just the first one.**
  The "create package" form was drawn only while a plan had no package at all,
  and a package's name was a link to the ordinary product screen — so a second
  package for the same plan (a three-month one beside the monthly one) could
  not be made here, and no price could be changed here. Every package of a plan
  now carries its four price boxes with what it sells for today, saved from the
  page; the create form is always offered, so a plan can sell as many packages
  as the operator wants. Clearing a box withdraws that term, the same "not
  sold" the product screen writes, and a package cannot be left with no price
  at all.
- **The Panelica Licences page sells three and six months too.** It offered a
  monthly and an annual price box, so a partner who wanted to sell a quarter or
  a half year had to leave the page and build the product by hand — although
  PNLCS bills both cycles and Central now sells them as a 3- or 6-month term.
  The page has a box for each of the four terms it can bill, each pre-filled
  from the plan's own list price, with what the term costs the partner beside
  it (months at the monthly price, as Central charges them) and the margin
  badge per term.

  Central sells any term of 1 to 12 months, but a billing cycle here is a
  column on the pricing table and a rhythm the invoicing, renewal and upgrade
  code follows, so 1, 3, 6 and 12 months are the terms a product can actually
  recur on. A 2- or 7-month product would have nowhere to renew.

## 1.22.0 — 2026-11-10

A stable release, offered to every installation. Most of it is the Panelica
licence module catching up with what the partner API can actually do: a key can
be sold for a term of 1 to 12 months, the server a key is bound to can be
freed, a key can be ended for good, and the page says what the balance has been
doing. Around it: the product description is translated and has a small
Markdown editor, the product form edits one price in the shop currency, a
Polish shop can name the National Bank of Poland as its official rate source,
and the front page no longer waits for the panel on every visit.

Thank you [@hedon77](https://github.com/hedon77) (#415, #416, #417, #423),
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#418, #419, #421) and
[@hestiacn](https://github.com/hestiacn) (#420), whose report fixed nine places
rather than the three it named.

**One thing to know about terms.** A three- or six-month plan is sold as a term
only where the connected Panelica Central sells one; that is read from
Central's own published schema, not assumed. Where it cannot, the period is
refused when the order is placed, as before — converting it as a monthly key
would charge one month for three. Central gained the ability on 10 November, so
an up-to-date Central sells it today.

### Added

- **Panelica licences: sell a term of 1 to 12 months.** Central sells a key
  either on one of its own cycles or for a term of months paid up front, and
  PNLCS refused every cycle but monthly and annual at order time — a
  three- or six-month plan could not be sold at all. Quarterly and
  semi-annual products are sold as a term now, and a renewal buys exactly the
  months the customer paid for instead of one period. A longer cycle than a
  year is still refused, because Central cannot sell it.
  **Only where Central can do it:** whether the connected Central sells a term
  is read from its own published schema, remembered for a few hours and asked
  again on every sync. Where it cannot, the period is refused at order time as
  before — converting it as monthly would charge one month for three.
- **Panelica licences: free the server a key is bound to.** A key remembers
  the machine it was activated on, so a rebuilt or replaced server left the
  customer unable to activate it again and the partner asking Panelica
  support. There is a button on the service now, and the panel stops naming a
  machine the key is no longer tied to.
- **Panelica licences: end a key for good.** An operator decision of its own,
  deliberately not what terminating a service does — that suspends, so the
  period the customer paid for is not thrown away and a termination by mistake
  can be undone.
- **Panelica licences: what the balance has been doing.** The page showed the
  figure and nothing else, so a renewal refused for want of balance meant
  opening Central to find out where the money went. The month's movement and
  the last ten entries — what each was, what it moved and what it left behind
  — are on the page.
- **The product description in every active language.** The admin description
  is now a tab per active language, with the same Markdown toolbar and a button
  that starts a translation from the default text. A visitor reads the
  description in their own language and falls back to the default where there
  is no translation. New `product_translations` table (#415).
- **The National Bank of Poland as an official rate source.** A Polish shop can
  name NBP next to TCMB: with NBP chosen and the shop currency PLN, its table A
  drives every rate and the commercial providers only fill the codes NBP does
  not publish. The invoice prints NBP, the reference kind, the date and the
  table number. An unreachable NBP, or a shop that is not in PLN, leaves the
  commercial rates in place (#417).
- **A small Markdown editor for the product description.** A toolbar (bold,
  italic, heading, lists, link, quote, code) over the existing textarea — no
  editor library and no build step. The description is rendered as formatted
  HTML on the configure page and the SSL service page, and as a bounded plain
  excerpt in the store listing and the upgrade and homepage cards. Existing
  plain descriptions keep working (#414).

- **The setup fee is charged.** Every product has always had a one-time setup
  fee per billing cycle and the form saved it, but nothing read it: a plan
  priced at "100 a month plus 50 setup" was sold for 100. It now appears in the
  basket, in the checkout summary and as its own line on the first invoice,
  taxed as its product is. It is not a hosting line, so renewals never repeat
  it. The two-year and three-year setup columns can be set at last (#411).

### Changed

- The sign-up form keeps the billing address title and fields but drops the
  line saying invoices are issued to that address: it read as a billing-email
  note, and the address is asked at checkout and on the profile page anyway.
  The hint stays on the checkout card, where an address is entered for an
  invoice (#423).
- **The product form edits one price, in the shop currency.** It offered a
  price block per currency, but the customer is always charged the shop
  currency's price converted at the daily rate — the other rows were stored and
  never read. One block now, with a hint saying so; saving touches only the
  currency the form carried, so an old row in another currency is left exactly
  as it was rather than reset to the form's defaults (#416).
- The live demo links (README badge, the installation tip, the demo seeder) point
  at `demo.pnlcs.com`, where the demo now runs (#418).

### Fixed

- **Avatar initials work for names in any script.** The client top bar, the
  staff list and the container cards cut the first byte of a name, so
  Chinese, Japanese, Turkish or accented names showed a broken character or
  an empty circle. A new `initial()` helper takes the first character (a whole
  emoji when intl is installed) and upper-cases it for its script (#420). The
  project message list, a fourth place doing the same, uses it too.
- **Every stored status is read through one helper, so none is left in
  English.** `status_label()` has turned a stored status into the reader's
  language since the invoice pass; nine places had not caught up. The filter
  tabs on the order, service and ticket lists wrote All, Pending, Suspended,
  Customer Reply, On Hold … as English literals inside the loop that draws
  them, and six more views — the admin client list, the project list and
  detail, the customer's domain list and detail, and the running-apps panel —
  still printed `ucfirst()` on the raw word. All nine go through the helper
  now: a status with a translation is translated in all five languages, one
  without still reads as words rather than a key, and what each tab filters by
  is unchanged (#420).
- **A language whose flag is not a country's is drawn, not left blank.**
  flagcdn serves ISO 3166-1 alpha-2 codes only, so a regional code such as
  `es-ct` (Catalan — one we ship) answered 404 on both its png and its svg: the
  admin language list showed an empty cell and the customer's language selector
  a broken image. Flags now go through one component that draws the Senyera
  itself and, for a code nobody serves, stands the code in rather than a
  picture that cannot load (#420).

- **A translation typed into the product form is not thrown away.** The
  language tabs read their old input with a bracketed key, which `old()` never
  matches, so a refused save came back with the default description intact and
  the translation gone.
- **The store listing asks for the descriptions once.** Each card asks the
  product for the description in the visitor's language, which was two queries
  per product: ten products took the page from 43 to 63 queries. The
  translations are eager-loaded on the store, the homepage plans and the
  upgrade screen.
- **The front page no longer waits for the panel on every visit.** With the
  app showcase switched on, each visit asked Panelica for its app catalogue
  before the page could be drawn, so the most visited page was only as fast as
  the panel (and, with the panel down, as slow as its timeout). The catalogue
  is now kept for five minutes, a failed read for one. Featured apps, order,
  selling lines and apps not for sale still change at once.

- **A top-up or a payment for several invoices is counted once.** Income by
  Product and Sales Tax Liability counted an Add Funds invoice and a mass-pay
  invoice as revenue, although the money they take becomes account credit that
  then pays other invoices — the invoices that carry the actual products. Both
  reports now leave them out, as the affiliate commission base already did
  (#412).
- **Income by Product is worth what the invoice charged.** A line's value is
  its price times its quantity, and where a line was written with no quantity —
  a cart config option, or a WHMCS import — the report made it worth nothing
  while the customer had paid for it. It now reads the quantity the way the
  invoice does.
- **Panelica resources are shown only where they mean something.** The panel's
  own limits (`res_*`) appeared on a product with no Panelica module, so an
  SSL certificate was advertised as "1 GB RAM, 1 vCPU, 5 GB". The card is now
  hidden for another panel's module and for an SSL certificate, a product
  switched to SSL loses those keys, and existing SSL products are cleaned up by
  a migration. A product with no module at all keeps what the operator typed in
  (#413).

### Database changes

- `2026_11_09_000002_create_product_translations_table` — adds
  `product_translations` (product, language, description), unique per product
  and language, removed with its product. It adds a table and touches nothing
  else; a product's own `description` stays the default language's text.
- `2026_11_09_000001_strip_panelica_resources_from_ssl_products` — removes
  `res_*` and `panelica_*` from the `config_options` of products of type `ssl`,
  and clears the server module a hidden form field used to keep on them. It
  touches no other product. It cannot be undone: the keys it removes describe a
  hosting plan an SSL certificate never had, and `down()` says so rather than
  pretending to restore them.

### Security

- **The product description cannot carry script.** It is now rendered through
  Markdown with the input treated as text and unsafe link schemes dropped. The
  conversion on its own escapes a bare `<script>` but passes
  `<img src=x onerror=...>` through and leaves a `javascript:` link live, which
  would have been stored cross-site scripting on the store, the configure page
  and the SSL service page, reachable by anyone who may edit a product.

### For theme and module authors

- The Panelica licence module gained `unbindServer()` and `cancelLicense()`,
  and `PartnerAccount::sellsTerms()` says whether the connected Central sells a
  term of months. Anything that drives licences should ask that before offering
  a period Central cannot sell.
- New component `<x-language-flag :code="..." size="24x18" :alt="..." />`, and
  `fallback="badge"` where a missing flag should still fill a table cell. A
  theme that renders a language flag should use it rather than building a
  flagcdn URL, or a regional code draws a broken image.
- `Product::localizedDescription()` and `Product::hasDescription()` read the
  description for the current language. A theme that shows the description
  should test `hasDescription()` rather than the `description` column, or a
  product translated but left empty in the default language reads as having no
  description. Eager-load `translations` where products are listed.
- The official rate source may now be `nbp`; the key is reserved, so an
  operator-added provider can no longer be called `nbp` (nor `tcmb`).
- `Product::descriptionHtml()` returns the description as HTML and
  `Product::descriptionText()` as a plain excerpt. A theme that prints the
  description itself should use one of them — and `descriptionHtml()` with
  `{!! !!}`, never the raw column.
- A new invoice item type, `Setup`, carries a product's one-time setup fee and
  the service id in `rel_id`, like a `Hosting` line. Anything that groups
  invoice lines by type — a report, an export, an accounting integration —
  should expect it. `Product::setupFeeFor($cycle, $currencyId)` returns the fee,
  or zero where there is none.

### Views a theme may override that changed

- `admin/products/partials/description-tabs.blade.php` (new),
  `admin/settings/general.blade.php`, `legal/en/terms.blade.php`,
  `legal/tr/terms.blade.php`,
- `admin/products/edit.blade.php`, `admin/products/create.blade.php`,
  `admin/products/partials/markdown-editor.blade.php` (new),
  `client/cart/index.blade.php`, `client/cart/checkout.blade.php`,
  `client/cart/store.blade.php`, `client/cart/configure.blade.php`,
  `client/services/upgrade.blade.php`, `client/ssl/show.blade.php`,
  `sections/hosting-plans.blade.php`

## 1.21.0 — 2026-11-09

A stable release, offered to every installation. The headline is that **account
credit is a payment, not a discount**: an invoice paid from the balance used to
have its total written down to zero, so the document printed a gross of zero and
the shop's figures lost the sale. Around it: Add Funds now follows the proforma
scheme end to end, the admin domain screen gained the four things it was missing,
two registrars can set WHOIS privacy, a missing registration date is filled from
the registrar or RDAP, and PNLCS speaks Italian.

Thank you [@hedon77](https://github.com/hedon77) (#398, #399, #400, #401, #402,
#405), [@vvezzola](https://github.com/vvezzola) (#403),
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#406, #407, #408) and
[@5eBeKs](https://github.com/5eBeKs) (#409).

**One thing to know after upgrading.** Every invoice that had credit spent on it
gets its `total` put back to the gross value, and the credit is taken off when
the balance is worked out instead. Nothing is re-charged and nothing is owed
differently: what the customer still has to pay is identical before and after.
What changes is what the document and the reports show — an invoice paid from a
120 balance reads 120 with 120 credited, not 0. Issued invoices keep their
numbers.

### Added

- **WHOIS privacy for HRD and OVH.** Both registrars can now switch a domain's
  WHOIS privacy from the panel (client area and admin), and the daily sync reads
  the state back into `id_protection`: HRD via `domain/privacySet`, OVH via its
  WHOIS opt-in (OWO).
- **A registrar can say it has no transfer lock.** A module implementing the new
  `App\Contracts\CannotManageTransferLock` marker (HRD, Manual) no longer shows
  a Lock/Unlock control that could only pretend to work.
- **The admin domain screen does the whole job.** A domain can be deleted, its
  billing edited, the add-domain form validates what it is given, and prices are
  shown in the currency the shop sells in.
- **A missing registration date is filled in.** The daily sync and the admin
  sync button ask the registrar first and fall back to RDAP, so domains imported
  without that date stop showing a blank. The RDAP pass is capped per run
  (`DomainSyncRdapMaxPerRun`) so a large import does not turn into a flood of
  lookups.
- **Pay a covered order from the balance.** Checkout shows the account balance
  and, when it covers the order, lets the customer pay with it instead of going
  out to a gateway.
- **Staff can email a customer the link to add a card**, with its own template
  an operator can reword like every other customer email.
- **Italian.** A complete translation (#403), joining the languages already
  shipped.

### Changed

- The domain screen — staff and client — hides the transfer-lock control for a
  registrar whose API has none (HRD, Manual), instead of reporting a change it
  did not make.
- A customer reading a ticket sees the staff member's first name, not the name
  they sign in with.
- Cancel on the server edit dialog closes the dialog, not the form inside it.

### Fixed

- **Account credit is a payment, not a discount.** Spending credit used to lower
  `invoices.total`, so a balance-paid invoice printed a gross of zero, the
  revenue reports lost the sale, and a partly-credited invoice showed a total
  that matched no line on it. The gross stays the gross, the credit is recorded
  and taken off when what is due is worked out, and checkout decides an order is
  covered from what is actually due.
- **A partial refund leaves a paid invoice paid.** Refunding part of a payment
  moved the invoice back to partially paid, which then chased the customer for
  money they had already handed over. Only a refund that clears the whole lot
  reopens it.
- **Add Funds invoices follow the proforma scheme.** A top-up is a payment on
  account, not a supply. It is now numbered and typed the same way — a PRO-
  proforma when that scheme is on, instead of a PRO- number carrying the `vat`
  type default that made the document print as an ordinary invoice. A top-up
  stays untaxed, and paying one issues no VAT invoice: the money becomes
  credit, and VAT is charged on the services that credit later pays.
- **A paid Add Funds proforma stays visible.** "Hide paid proformas" hid every
  paid proforma, assuming a VAT invoice replaced it. A top-up has no VAT
  invoice, so hiding it made the payment disappear from every list. Only a
  proforma whose VAT invoice exists is hidden now.
- **An affiliate commission on tax-inclusive prices leaves the tax out**, so the
  shop does not pay commission on money it collects for the tax office.
- **The OVH sync no longer takes a transfer date for a registration date.** OVH
  reports when a domain entered that account; for a domain transferred in, that
  is the transfer, and writing it over a correct date from RDAP made the domain
  look younger than it is.

### Database changes

- `2026_11_07_000001_credit_as_payment_restore_gross_totals` —
  `invoices.total` is set back to the gross value with
  `ROUND(total + credit, 2)`. It adds back exactly what the old code took off;
  `down()` subtracts it again. Invoices with no credit are untouched.
- `2026_11_07_000001_seed_card_setup_request_template` — adds the **Card Setup
  Request** email template on installations that already exist (fresh installs
  get it from the seeder), created through the model so every language gets its
  copy. It does nothing if a template with that name is already there, so an
  operator's own wording is never overwritten.

### For theme and module authors

- New optional marker `App\Contracts\CannotManageTransferLock`: implement it in
  a registrar module that cannot change the registry lock; the panel then hides
  the Lock/Unlock control for its domains. Modules that do not implement it keep
  the control, so nothing changes for them.
- `App\Contracts\SyncsDomainData::syncDomain()` may now also return
  `registration_date`. It is optional: a module that does not return it behaves
  exactly as before.
- Anything reading `invoices.total` as "what is left to pay" must change to read
  it as the gross and use `Invoice::amountDue()`. A module that charged the
  total was charging zero on a balance-paid invoice before this release.
- `dist/` is now ignored and export-ignored. If you build packages from a
  checkout, the output directory is no longer picked up by a stray `git add`
  and can never end up inside a package.

### Views a theme may override that changed

- `admin/clients/show.blade.php`, `admin/config/servers.blade.php`,
  `admin/domains/index.blade.php`, `admin/domains/show.blade.php`,
  `admin/invoices/show.blade.php`, `admin/settings/general.blade.php`
- `client/cart/checkout.blade.php`, `client/invoices/show.blade.php`,
  `client/invoices/partials/payment-notification-form.blade.php`,
  `client/tickets/show.blade.php`
- `emails/card-setup-request.blade.php` (new), `emails/invoice-overdue.blade.php`,
  `emails/payment-reminder.blade.php`, `pdf/invoice.blade.php`

## 1.20.0 — 2026-11-05

A stable release, offered to every installation. Two registrars can now quote
their prices in the currency the shop sells in, and the rest is the second half
of the VAT family that 1.19.0 started: with **Prices include tax** switched on,
a promo code and a percentage late fee were both worked out on the wrong
figure.

Thank you [@hedon77](https://github.com/hedon77) (#391) and
[@5eBeKs](https://github.com/5eBeKs) (#394, #395, #396).

**Two things to know after upgrading**, both only with **Prices include tax**
on, and neither touching anything already issued.

A promo code now comes off the price the customer was shown. It was taken off
the net, so a 10% code on a 120 line at 20% VAT took 10 off instead of 12 and
the customer paid 110 for what the shop advertised at 108.

A percentage late fee is now a percentage of what the invoice lines add up to,
rather than of the subtotal — which in that mode is the figure with the tax
already taken out. A 5% fee on an overdue 120 was 5 and is now 6. A flat fee
does not change, and neither mode changes when prices have tax added on top.
Fees already charged stay as they are.

### Added

- **Registrar prices in the shop's currency.** HRD and OVH quote in their own
  currency; what they hand over is now converted into the currency the
  installation sells in before it reaches the price list, so the margin is
  worked out on comparable figures. **Setup → Registrars → Add TLDs**.
- **Work with the price list once it is long.** Domain pricing sorts by any
  column, exports and imports as CSV, and rows can be deleted in bulk — the
  screen an import of several hundred extensions leaves behind (#391).

### Changed

- **The OVH price sync reads the public order catalogue**, which answers for
  every extension at once instead of one cart per extension.
- **The bulk delete button sits in the page header** with the other actions on
  the domain pricing screen, rather than below the table.

### Fixed

- **A promo code comes off the price shown, with prices that include tax.**
  The code was applied to the net and the tax recalculated on top, so the
  discount the customer saw was not the discount they got (#395).
- **A percentage late fee is a percentage of the invoice.** It was worked out
  on the subtotal, which with prices that include tax has the tax taken out,
  so the fee came to less than the rate the operator set (#396).
- **A promo code takes tax off its taxed share only.** On an invoice mixing
  taxed and untaxed lines the whole discount was treated as taxed (#394).
- **OVH cart prices are actually fetched.** The call that read them asked for a
  cart that had not been filled, so every extension came back without a price.
- **A margined price is rounded to the cent.** A margin on a converted price
  produced figures with four decimals, which the price list then stored.
- **The register column on the pricing screen is labelled**, and export and
  import line up with the rest of the toolbar.
- **One page of apps asks the panel one question less** on the Panelica server
  module, and stops asking at all once the panel answers 429 (#386).
- **Polish says "Import CSV"** where it had been left as the English string
  without being marked as such.

### Views a theme may override that changed

- `resources/views/admin/config/domain-pricing.blade.php`

## 1.19.0 — 2026-11-03

A stable release, offered to every installation. Two registrars can now fill
the domain price list themselves, and the pricing screen can be worked with
once it holds hundreds of rows. The rest is a family of VAT faults on
invoices: five of them, all in the same place — a discount line that carried
no VAT rate of its own, and a buyer whose exemption nothing read.

Thank you [@hedon77](https://github.com/hedon77) (#387) and
[@5eBeKs](https://github.com/5eBeKs) (#388, #389, #390, #392, #393).

**One thing to know after upgrading.** On an invoice whose lines carry their
own VAT rates — the ones built in **Billing → Invoices → New**, or from a
catalogue product — a discount is now written as one line per rate instead of
one line without a rate. That changes what such an invoice adds up to, and in
the customer's favour: a 10% group discount on lines of 100 at 20% and 100 at
10% used to be taxed 30 and totalled 210, with the discount missing from the
VAT table entirely, so the table declared a net of 200 against a subtotal of
180. It is now taxed 27 and totals 207, and the table reconciles. **Invoices
already issued are not touched**; this applies to invoices raised from now on.
An invoice for a buyer marked tax exempt now carries no VAT on a line even
when a rate is chosen for it.

### Added

- **Fill the price list from the registrar.** HRD and OVH can hand over every
  extension they sell, with its pricing category and its real grace and
  redemption periods, instead of the operator typing them in. **Setup →
  Registrars → Add TLDs** (#387).
- **Find an extension on the pricing screen.** The screen is paginated and
  searchable by extension, which it needed once an import can put several
  hundred rows on it (#387).

### Changed

- **An imported extension arrives switched off, and with no country assumed.**
  Every price column defaults to 0, so an extension that arrived enabled was
  on sale for nothing until somebody ran the price sync and noticed. The
  import also no longer assumes Poland when the installation has not said
  which country it sells from.

### Fixed

- **A discount on an invoice with more than one VAT rate takes the tax off
  each rate.** The discount line carried no rate of its own. `lineTax()` falls
  back to the invoice's rate for a line without one, and the invoice's rate is
  0 when its lines carry more than one — so the discount took no tax off at
  all, and because the line had no label the VAT table skipped it, leaving a
  table that disagreed with the invoice's own subtotal. One line per rate now,
  each carrying that rate, its label and its rule (#390).
- **A promo code is split the same way.** The same fault, reached through a
  code rather than a client group. No invoice issued today changes, because
  order and renewal lines carry a single invoice-level rate; this is in place
  before they carry their own (#393).
- **A buyer marked tax exempt is not charged a line's VAT rate.** The invoice
  builder offered the client's tax rule whether or not the client was exempt,
  and only the path without line rates read the exemption. A line of 100 at
  20% for an exempt client was taxed 20. A zero-rate rule keeps its label, so
  `zw.` and `np.` still print and still have their row (#389).
- **An exempt buyer's older invoice is no longer left half taxed.** Editing
  one line of an invoice whose tax sits on the invoice rather than on its
  lines gives every line an explicit rate first, which turned it into a
  per-line invoice — the path that does not read the exemption. The edited
  line went to zero and the untouched ones kept 20%, on a document marked
  exempt.
- **The VAT invoice for a paid proforma names the proforma's buyer.** It took
  the money from the proforma and the buyer from the client record as it stood
  when the payment arrived. A client who changed their name, address or tax id,
  or became exempt, in between got a VAT invoice naming a different buyer from
  the one that was billed — marked exempt while carrying the proforma's tax. A
  buyer column the proforma left empty is still read from the client, as
  before (#392).
- **An affiliate's commission counts the line quantity.** The base summed the
  unit amounts and subtracted the discount line, which does count the
  quantity: a line of three at 100 in a 10% group gave a base of 70 where 270
  was sold, and at a quantity of ten it gave 0, so no commission was earned at
  all (#388).
- **The Apps page no longer loses its buttons.** The last line of the page's
  script set an attribute on the catalogue's counter without looking for it,
  and the counter is only on the page when containers are in the plan, the
  customer may install one, and the panel answered with the catalogue. On any
  other page it threw, and the throw stopped the rest of the script, so the
  apps the customer already runs lost their controls too. The page's extra
  calls — the catalogue, the plan's room, the account's domains, the access
  details — are now each allowed to fail on their own, and the page says the
  catalogue could not be read instead of reporting an empty plan (#386).

### Database changes

None. No migration in this release.

### For theme and module authors

- **A registrar module may implement `importTlds(): array`**, returning
  `['success' => bool, 'message' => ?string, 'added' => int, 'skipped' => int]`.
  It is discovered with `method_exists`, so a module without it is unaffected
  and simply does not offer the button.
- **A server module may implement `containerCatalogue(Service): ?array`**,
  returning null when the catalogue could not be read. The client Apps page
  prefers it over `containerTemplates()` when it is there, so a module with
  only the latter keeps working; the difference is that null lets the page say
  the catalogue failed rather than that the plan has no apps.
- `InvoiceService::groupByVat(Collection): Collection` and
  `InvoiceService::vatOf(Collection): array` are public, for code that adds a
  discount line and needs it to carry the VAT of the lines it discounts.
- `PanelicaModule::containerTemplates()` is now `containerCatalogue() ?? []`;
  its own contract is unchanged.

### Views a theme may override that changed

- `resources/views/admin/config/domain-pricing.blade.php` — pagination, the
  search box and the "Add TLDs" button (#387).
- `resources/views/admin/config/registrars.blade.php` — the "Add TLDs" button
  and its confirmation (#387).
- `resources/views/client/services/hosting/containers.blade.php` — the
  catalogue counter is only touched when it is on the page, and the empty
  catalogue has two messages instead of one (#386).

## 1.18.0 — 2026-11-02

A stable release, offered to every installation. Five fixes, three of them
found by reading the code behind a bug report rather than the report itself:
an Enom customer could not change their nameservers at all, a client group's
discount was short by the line quantity, and a hosting panel that accepted a
connection and then went quiet could leave a customer looking at half a page.
OVH registrations now go under the customer's own contact at OVH.

Thank you [@5eBeKs](https://github.com/5eBeKs) (#383, #384) and
[@hedon77](https://github.com/hedon77) (#382, #385).

**One thing to know after upgrading.** A domain ordered through OVH is
registered under **the customer's own OVH contact**, created once per customer
and reused, instead of the operator's. Existing domains are untouched; the
contact OVH holds for each one is read back on the nightly sync and recorded,
so the panel can show who owns what. If you map it to a client custom field
(Setup → Registrars → OVH → *OVH contact field*), the id is stored there too,
the way HRD's CSA field works.

### Added

- **The OVH contact field.** A client custom field may hold the customer's OVH
  contact id, so it is visible and editable next to the rest of their details
  (#385).
- **The owner contact on a domain.** `domains.registrar_contact_id` records
  which contact at the registrar owns the domain, filled on registration,
  transfer and the nightly sync (#385).

### Changed

- **An asynchronous registrar's domain is no longer called active before it
  is.** A module may now say what status a registration left the domain in;
  OVH says `pending`, because OVH processes the order after the call returns.
  The seven other registrar modules say nothing and keep today's behaviour
  (#385).
- **The price-sync messages name the registrar being synced.** With two
  registrars able to sync prices, both buttons said "from HRD" (#382).

### Fixed

- **An Enom customer can change their nameservers.** The module numbered them
  from the array key, and both callers hand it a list keyed `ns1`…`ns5`; on
  PHP 8 `'ns1' + 1` is a TypeError, which `DomainService` caught and reported
  as the registrar refusing. So the client area could not change them and a
  newly provisioned Enom domain never got them. The admin screen passed a
  plain list, which is why it worked there (#383).
- **A client group's discount counts the line quantity.** It was computed
  from the unit amounts, while the invoice total and its tax are both
  `amount × quantity` — so a group discount on a line of two was half what the
  group grants (#384).
- **A quiet hosting panel can no longer truncate a customer's page.** Every
  call to a Panelica server set a timeout for connecting and left the one for
  answering at thirty seconds, and the Apps page asks the panel up to sixteen
  questions. A panel that accepted the connection and then went quiet spent
  the whole PHP request, PHP-FPM killed the worker mid-response, and the
  browser showed `ERR_HTTP2_PROTOCOL_ERROR` on a 200 with nothing in the log —
  blank, or a few apps, on the same account minutes apart. On a customer's own
  page each call now waits at most eight seconds and all of them share one
  twenty-second budget; off it, nothing changed, because the scheduler and the
  queue retry (#320, #386).
- **An OVH order number no longer lands in the PNLCS order column.**
  `domains.order_id` is the order the domain was bought on, and the step that
  activates a paid order's pending domains finds them through it.

### Database changes

- `domains.registrar_contact_id` — nullable string, migration
  `2026_11_02_000003_add_registrar_contact_id_to_domains`. Empty on every
  existing row; filled by the next registration, transfer or sync (#385).

### For theme and module authors

- A registrar module's `register()` and `transfer()` may return `status`; it is
  the status the domain is left in. Returning nothing keeps the old behaviour
  of going active (#385).
- `Domain::$fillable` gains `registrar_contact_id`; `SyncsDomainData`'s return
  shape documents it.
- `OvhRegistrar::orderDomain()` returns `['order_id', 'contact_id']` rather
  than the order id alone.

### Views a theme may override that changed

- `resources/views/admin/config/registrars.blade.php` — the price-sync button
  passes the registrar's name to its confirmation (#382).

## 1.17.0 — 2026-11-02

A stable release, offered to every installation. It is the permissions and
credentials release: what a staff account, an API key and an invited client
login may do is now the same question wherever it is asked, the credentials in
the settings table are encrypted at rest, and two gateways stopped taking the
browser's word for which invoice a payment was for. Two new integrations come
with it — the OVHcloud registrar, and purchase-price sync for HRD and OVH — and
invoice templates can now be per language.

Thirty-three changes from [@ertugrulkeyvan](https://github.com/ertugrulkeyvan)
(#349, #350, #352, #353, #354, #355, #358, #359, #360, #362, #363, #364, #366,
#367, #368, #369, #370, #371, #373, #374, #376, #377, #378, #379, #380),
[@hedon77](https://github.com/hedon77) (#351, #356, #357, #361, #365, #375,
#381) and [@cahthuranag](https://github.com/cahthuranag) (#372). Thank you.

**Five things to check after upgrading, if they apply to you.**

**An API key may do less than it did.** Eleven endpoints now ask for the
permission the panel asks for the same action, which is stricter than the one
they asked for before: recording a payment or a transaction and adding credit
need `manage_invoices` (they took the *create* permissions); a domain's
transfer code and registrant details need `manage_domains` (they took `list_domains`);
the mail history needs `view_activity_log`; editing or deleting a ticket reply
needs `manage_tickets`; and a client note, contact or login needs
`edit_clients`. If an integration signs in with a narrow key, widen the key or
split the work before upgrading (#362).

**Credential settings are encrypted at rest** — the mail password, the Google
and GitHub client secrets, the reCAPTCHA secret and the OpenAI, Twilio,
FraudLabs and MaxMind keys. A migration encrypts what is already stored.
`APP_KEY` is what reads them back, so a database restored without its `.env`
can no longer read them: keep `.env` in your backups, which the security
checklist already asked for (#379).

**An uploaded invoice template is now named per language.** The one
`custom.html` becomes `<LANGUAGE>_invoice_template_v<VERSION>.html`, picked by
the language the invoice was issued in, with English as the fallback. A
migration copies a template you had switched on to
`<DefaultLanguage>_invoice_template_v1.00.html`, so it keeps printing; the old
file is left where it is (#361).

**A headless install's administrator no longer has a password you can guess.**
`php artisan db:seed` prints a random one once, or uses
`PNLCS_ADMIN_PASSWORD` if you set it. The install wizard is unaffected (#373).

**The SSL certificate download needs `manage_services`.** It carries the
private key, which is as good as the site's identity, so `view_services` is no
longer enough (#363).

### Added

- **The OVHcloud registrar.** A full module: register, transfer, renew,
  nameservers, EPP code, transfer lock, availability and the nightly sync,
  against `api.ovh.com` with OVH's signed-request scheme and the EU, Canada and
  US endpoints. Registration goes through OVH's order cart, which is how OVH
  sells domains (#381).
- **Purchase-price sync from the registrar.** HRD and OVH can fill in
  Setup → Domain Pricing: set a *Margin (%)*, press *Sync prices*, and the
  extensions whose auto registrar is that module take the registrar's price
  plus the margin, rounded up. Only those extensions are touched, a price the
  registrar does not publish leaves yours alone, and every change is written to
  the module log. The sync refuses if the registrar does not quote in your shop
  currency (#375, #381).
- **Per-language invoice templates.** Upload
  `<LANGUAGE>_invoice_template_v<VERSION>.html` files and each invoice prints
  in the language it was issued in — frozen on the invoice, so a customer who
  later switches language still reprints the same document. Example PL, EN and
  DE templates ship in `database/invoice-templates/` (#361).
- **Official exchange-rate sources you define.** Next to the built-in TCMB
  reader, Setup → General Settings takes a list of publishers: where the rate
  is published, which fields of the JSON answer hold the rate and its date,
  which way round it is quoted, and whether a stale answer is used or refused.
  The invoice prints that publisher, kind, date and reference. Nothing ships a
  provider, and a list that does not validate yields none (#372).
- **A product may keep its own suspension and termination days.**
  Products → edit → Automation: *suspend after* and *terminate after*, in days.
  Empty, the general Automation settings apply as before (#380).
- **A Panelica server's TLS certificate can be checked.** A box on the server
  record, off by default, because a panel reached by IP or with its own
  certificate would stop answering the day it were on for everybody (#377).
- **The company website is its own field**, separate from the panel address
  that mail links are built from. The invoice prints the website and falls back
  to the panel address, so an installation that only ever filled one keeps
  printing what it printed (#365).
- **The staff of a department are told about a new ticket.** Admin accounts
  carry the departments they cover and whether they want the mail; nobody
  receives anything extra until somebody is added to a department (#350).
- **A registrar picker on the client domain form**, and the connection *Test*
  button for every registrar module that supports it, not only HRD (#381).
- **The VAT invoice names the proforma it was issued for**, in the customer's
  language, appended to the proforma's own notes (#357).

### Changed

- **A suspended service is shown, not worked on.** The customer can still open
  it and download what is theirs; the panel login, the module buttons and the
  hosting tabs are refused while it is suspended (#352).
- **A package change is refused while a renewal invoice is open**, and the
  proration charges every day already paid for — not at most one cycle, which
  charged the new price for the first of several paid-up cycles. An option
  change is priced when it is applied rather than when it was asked for (#358).
- **An unpaid Add Funds invoice is priced when it is paid.** An ordinary
  invoice keeps the rate it was raised at; an Add Funds invoice sells the shop
  currency itself and stays payable, so waiting was a way to buy balance at an
  old rate. Once any money has arrived on it, the rate stands (#371).
- **Email subjects are in the recipient's language**, with the ticket
  reference and the customer's own words kept verbatim so a reply by mail
  still lands on its ticket, and the service, domain and SSL subjects name what
  they are about (#351).
- **The renewal invoice note is in the customer's language** (#356).
- **The acknowledgement for a ticket with no account does not quote it back.**
  The public contact form took any text and any address; it now sends the
  reference and the department, which is what the sender needs (#370).
- **The cart is behind the second factor**, as the client area is: a visitor
  passes straight through, a login that has given its password but not its
  second factor answers that first (#367).
- **Settings → General asks for the panel address and the company website
  separately**, and the domain pricing columns say which currency they are in
  (#365, #375).

### Fixed

- **A PayPal capture pays the invoice its order was opened for.** The invoice
  came from the browser's post or the unsigned webhook body; it is now read
  back from the order the capture belongs to, and the payment is recorded under
  PayPal's own id for the capture (#359).
- **A Mollie payment is one transaction however the webhook spelled its id**
  (#360).
- **A Tpay webhook certificate is fetched only from Tpay's own host.**
  Comparing the start of the address let `https://secure.tpay.com.example.net/`
  and `https://secure.tpay.com@example.net/` through, and redirects were
  followed unchecked (#368).
- **A catalogue logo is stored under what its content is**, not under the
  extension it arrived with, and an SVG is kept only without script, event
  handlers, embedded documents or links out. A URL is fetched only from a
  public address, each redirect checked the same way, with the connection
  pinned to the address that was checked (#369).
- **A payment notice does not turn a suspended service back on.** A bank
  transfer notice moves the invoice to *payment pending* before any money has
  arrived, and that read as nothing owed (#353).
- **A colleague invited onto an account no longer renames it** by saving their
  own profile, which moved the account's contact address — and the invoices
  mailed to it — to theirs (#354).
- **Deleting an administrator or a role takes the rights editing does.** Staff
  management alone was enough to remove a full administrator (#355).
- **The client dashboard follows the login's permissions**, part by part, and
  the gateway endpoints an invoice page calls ask for the invoice permission
  and the second factor (#366).
- **Google and GitHub sign-in start without an earlier second factor.**
  `2fa_verified` is a session key, and a login carried it over from whoever
  held the session before (#367).
- **Wrong second-factor codes are counted per account**, not only per visitor:
  six digits do not survive a guesser who changes address or session (#374).
- **Changing a password signs that login's other sessions out** (#376).
- **A Proxmox backup belongs to the service it was taken for**, not to every
  archive under a guest id — Proxmox hands a freed id to the next guest, so a
  customer could see and restore the backups of a terminated one (#364).
- **Building or claiming a server account from the admin client page needs
  `manage_services`**, and a panel account another live service already manages
  is not linked twice. The Panelica partner key, Central address and install
  link need `manage_servers`: they decide what a customer's install command
  downloads and runs as root (#363).
- **An address-bar domain search is rate-limited** like the form it mirrors
  (#370).
- **A deleted client no longer keeps its email address taken** (#349).
- **The shadowed copy of a translation key no longer drifts.** Each language's
  `admin.php` writes some keys twice — once nested, once flat — and Laravel
  reads the flat one, so the invisible copy kept going stale.

### Security

- Credential settings encrypted at rest (#379).
- Browser headers on every page: `X-Frame-Options: SAMEORIGIN`,
  `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: strict-origin-when-cross-origin`, and
  `Strict-Transport-Security` over HTTPS. A header the web server already sends
  is left as it is (#378).
- The eleven API endpoints that asked for less than the panel does (#362).
- The SSL private-key download, the server-account actions and the Panelica
  partner credentials (#363).
- The PayPal and Mollie payment identity fixes (#359, #360).
- The Tpay certificate host and the catalogue logo fetch (#368, #369).
- The per-account second-factor limit, the password change ending other
  sessions, the social sign-in second factor, and the seeded administrator's
  random password (#373, #374, #376, #367).
- The official-rate publisher is fetched only from a public address, and its
  API key is encrypted with the other credentials (#372).

### Database changes

- `invoices.language` — nullable, migration
  `2026_10_31_000001_add_language_to_invoices`. The language an invoice was
  issued in, stamped from the customer's at issue time (#361).
- `products.suspend_after_days`, `products.terminate_after_days` — nullable,
  migration `2026_11_02_000002_add_suspension_days_to_products`. Empty means
  the general Automation settings, which is every existing row (#380).
- `settings` rows for the eight credential keys are rewritten encrypted by
  migration `2026_11_02_000001_encrypt_credential_settings`. It is idempotent
  and reversible (#379).
- No table change: migration
  `2026_11_01_000001_keep_the_uploaded_invoice_template` copies an uploaded
  `custom.html` to its language-named name (#361).
- New settings, no migration: `CompanyWebsite` (#365),
  `OfficialRateProviders`, `OfficialRateApiKey`, `ExchangeRateCurrency`
  (#372). `InvoiceTemplate` and `InvoiceTemplateName` are no longer read.

### For theme and module authors

- `InvoicePdfService::customTemplate()` takes the invoice; `languageTemplates()`,
  `parseTemplateFilename()`, `defaultLanguage()` and `languageTemplatePath()`
  are new. `placeholderVars()` renders in the invoice's language itself.
- `Invoice::stampBillingRate()`, `Invoice::refreshAddFundsRate()` and
  `Invoice::addFundsDescription()`.
- `Service::hasOpenRenewalInvoice()`; `SuspensionCommand::graceDays()` takes an
  optional product and `SuspensionCommand::behindFor()` is the single question
  the suspend and unsuspend runs both ask.
- `Setting::SECRETS` and the `App\Casts\SecretSettingValue` cast: a value
  carrying the `pnlcs-enc:` prefix is decrypted on read, so a row written
  before this, a `pluck('value', 'setting')` without the row's name, and a
  module that encrypts its own value all still work.
- `ServerAddress::publicAddressFor()` and `ServerAddress::resolveEntry()` —
  the address guard for any outbound fetch, with `resolveUsing()` to stand in
  for DNS in tests.
- `App\Services\OfficialRateProviders` (`all()`, `find()`, `normalise()`,
  `rateFor()`); `App\Support\ApiPermissionMap` remappings;
  `DockerAppImporter::imageExtension()`.
- A registrar module that offers `syncPrices()` gets a *Sync prices* button,
  and one that offers `testConnection()` gets a *Test* button.
- `app/Http/Middleware/SecurityHeaders.php` and
  `app/Http/Middleware/EndSessionAfterPasswordChange.php` are new middleware in
  the `web` group.

### Views a theme may override that changed

- `resources/views/admin/settings/general.blade.php` (the company card, the
  panel address and website, the language template list).
- `resources/views/admin/config/servers.blade.php` (the Panelica TLS box),
  `resources/views/admin/config/registrars.blade.php` (margin, sync) and
  `resources/views/admin/config/domain-pricing.blade.php` (currency, auto
  registrar).
- `resources/views/admin/products/edit.blade.php` (the per-product days).
- `resources/views/admin/ssl/show.blade.php` (the download button),
  `resources/views/admin/panelica-licenses/index.blade.php` (the account
  forms) and `resources/views/admin/clients/show.blade.php` (the registrar
  picker).
- `resources/views/emails/ticket-opened.blade.php` (the quoted content).
- `resources/views/admin/logs/module.blade.php`.

## 1.16.0 — 2026-10-31

A stable release, offered to every installation. It is the invoice-document
release: a VAT summary, the bank accounts and a payment QR code for custom
templates, a proforma that is called a proforma everywhere, and line items
that carry the tax rule they were issued under instead of a percentage
somebody typed. Thank you, [@hedon77](https://github.com/hedon77), for all
ten of them (#339, #340, #341, #342, #343, #344, #345, #346, #347, #348).

**Two things to do after upgrading, if they apply to you.**

The **payment QR** needs to know which currency an account is in, so the
bank-transfer gateway has a new per-bank *currency* field. It is empty on
every existing installation and the code is simply not drawn until it is
filled: Settings → Payment Gateways → Bank Transfer, one ISO code per bank
(`PLN`, `EUR`). Nothing else about the gateway changes.

**A proforma now says "Proforma"** on the PDF, on the admin and client invoice
pages and in the admin search. If you have a custom invoice template, the
`{invoice_type}` placeholder is the heading and `{?is_proforma}` tells the two
apart; a template that uses neither is unaffected.

### Added

- **A VAT summary for custom templates.** `{vat_summary}` renders the
  invoice's summary as a two-column table: the net total, one row per VAT rate
  — or per tax treatment, `zw.`, `np.` and the like — then the VAT total and
  the gross amount due. It is built from `Invoice::vatBreakdown()`, the same
  computation the built-in document and KSeF use, so the summary cannot
  disagree with the invoice it sits on. An invoice with no VAT renders nothing,
  so `{?vat_summary}…{/vat_summary}` hides the whole block by itself (#344).
- **The bank accounts as a placeholder.** `{company_bank_accounts}` prints the
  accounts configured in the bank-transfer gateway, one line each with the bank
  name, the currency and the number. It reads the gateway's own settings — no
  second place to keep the numbers — and prints nothing while the gateway is
  switched off (#345).
- **A payment QR code.** `{payment_qr}` renders an inline PNG the customer
  scans in their banking app. A Polish company invoicing in złoty gets the ZBP
  "Przyjazny Przelew" code against its złoty account; anybody else gets the EPC
  SEPA code against the euro account, with no amount in it, so the payer types
  the figure rather than being handed one in the wrong currency. Nothing is
  drawn for a settled invoice, with the gateway switched off, or when no
  account matches (#339).
- **A currency per bank account.** The bank-transfer gateway asks for an ISO
  code per bank slot (`bank_currency`, `bank2_currency`, `bank3_currency`), so
  the QR picks the account by currency rather than by position (#339).
- **The invoice type as a placeholder.** `{invoice_type}` is the localized
  heading (`Proforma` / `Invoice`) and `{is_proforma}` is non-empty only for a
  proforma, for the conditional blocks from 1.15.0 (#340).
- **Copy a product.** A *Copy* button on the products list duplicates a product
  with its pricing and opens the duplicate for editing. The copy arrives
  hidden: a draft nobody has finished should not be on sale, and the screen it
  opens on is where it gets its real name (#348).
- **A line item carries its tax rule.** The invoice's per-line VAT box offers
  the customer's tax rules instead of a free percentage, so a line can no
  longer drift from the rule it was issued under, and a catalog item carries a
  rule of its own that is applied when it is picked. A line whose rate matches
  no rule keeps it, offered as a legacy option (#347).

### Changed

- **A proforma is called a proforma.** The built-in invoice PDF heads it
  `Proforma` instead of `Invoice`, and so do the admin invoice page, the
  client invoice page and the admin search result. `Invoice::isProforma()` is
  the single test (#340, #343).
- **VAT rows group by tax rule, not by label.** One rule is one row on the
  PDF, the client and admin pages and in KSeF, whatever each line's label
  says; a line keeps the label it was issued with, so renaming a rule does not
  rewrite a document already sent; and two rules that share a name sum into one
  row instead of one of them replacing the other (#347).
- **The `{items}` amounts carry the currency.** The line figures are formatted
  with the same formatter as `{subtotal}`, `{tax}` and `{total}`, so a złoty
  invoice reads `100,00 zł` rather than `100,00` (#341).
- **The company postcode sits with the address.** Settings → General asks for
  the address, postcode, city and state together in the company card instead
  of keeping two of them among the registry identifiers. The setting keys are
  unchanged, so an installation that filled them sees its values in the new
  place (#342).

### Fixed

- **The automation screen no longer errors where `open_basedir` is in force.**
  Asking whether the container's scheduler is running read
  `/etc/supervisord.conf`; on a host that forbids that path PHP raised a
  warning, Laravel turned it into an exception and the whole screen was a 500.
  A host that will not let us read it is not running the scheduler there, which
  is now the answer (#346).
- **A currency added after an invoice had been formatted is no longer
  invisible.** `invoice_money_fmt()` remembered a missed lookup as well as a
  found one, so a queue worker that rendered an invoice before the operator
  added its currency printed `480.00 TRY` where `₺480.00` belonged, for the
  rest of that worker's life. Only currencies that exist are remembered now.
- **The payment QR never states an amount in a currency it is not in.** The
  złoty code is drawn only for a złoty invoice, and the SEPA code states no
  amount at all (#339).
- **A copied product is not on sale.** `replicate()` carries `hidden`, so
  copying a product that was on sale put `<name> - copy` in the customer store
  at the same prices (#348).

### Database changes

- `invoice_items.tax_rule_id` — nullable foreign key to `tax_rules`, null on
  delete, migration `2026_10_30_000001_add_tax_rule_id_to_invoice_items`.
  Existing rows are linked to the rule their stored label names, by label only
  and in one statement; "same rate" is not "same rule", so a line whose label
  matches nothing keeps a null rule and groups exactly as before (#347).
- `invoice_products.tax_rule_id` — the same, migration
  `2026_10_30_000002_add_tax_rule_id_to_invoice_products`. Catalog items are
  matched within the company's own country, because rule names repeat across
  countries (#347).
- New gateway settings, no migration: `bank_currency`, `bank2_currency` and
  `bank3_currency` under the bank-transfer gateway (#339).

### For theme and module authors

- `InvoicePdfService::paymentQr()` is public; `vatSummaryHtml()`,
  `bankAccountsHtml()`, `plainItemsHtml()`, `nrb()`, `zbpPayload()`,
  `epcPayload()` and `zbpChars()` are protected and overridable.
  `customTemplateVocabulary()` gains `vat_summary`, `company_bank_accounts`,
  `payment_qr`, `invoice_type` and `is_proforma`.
- `Invoice::isProforma()`. `Invoice::vatBreakdown()` groups by tax rule, eager
  loads `items.taxRule` (one query, not one per line) and sums groups that
  share a label; the array is still keyed by label with `rate`, `net` and
  `amount`, though not in that insertion order — read it by key.
- `InvoiceItem::taxRule()` and `InvoiceProduct::taxRule()`.
- `BankTransferModule::accounts()` (every shown bank with the shared holder),
  `bankByCurrency()`, `bank()` and `isActive()`.
- `invoice_money_fmt()` no longer caches a lookup that found nothing.
- New translation keys: `pdf.vat_summary_desc`, `pdf.vat_net_total`,
  `pdf.vat_total`, `pdf.vat_gross_total`, `pdf.proforma`,
  `admin.search.proforma_title`, `client.invoices.proforma_prefix`,
  `admin.messages.product_copied`.

### Views a theme may override that changed

- `resources/views/pdf/invoice.blade.php` (the proforma heading).
- `resources/views/admin/invoices/show.blade.php` (the per-line tax rule box,
  the proforma title) and
  `resources/views/admin/invoices/create.blade.php` (the rule on each line and
  on a picked catalog item).
- `resources/views/client/invoices/show.blade.php` (the proforma title).
- `resources/views/admin/settings/general.blade.php` (the address block).
- `resources/views/admin/products/index.blade.php` (the Copy button).

## 1.15.0 — 2026-10-29

A stable release, offered to every installation. It closes three security
defects reported to us privately this month and carries the invoice-template
work from #336. Thank you, [@hedon77](https://github.com/hedon77) (#336), and
thank you to the three researchers who reported privately and waited for a
fix: [Santosh Kumar Puppala](https://github.com/Santoshkumarpuppala), Sam Can
([@TailsNode](https://github.com/TailsNode)) and Ertuğrul Keyvan (ikahost).
They are now named in SECURITY.md.

**A link in a mail no longer comes from the request.** A password reset link
was built inside the web request, so its host was whatever the request
carried — and with every proxy trusted, that included `X-Forwarded-Host`,
which anybody can send. Ask for a reset for somebody else's address with a
forged host and the victim clicks a link in a genuine mail from your shop
that hands the token to another server. Reset, invitation and verification
links are now built from **Settings → General → Domain**, then `APP_URL`;
with neither set — or with an `APP_URL` only the server can reach, which is
what the container image writes when the operator passes none
(`http://localhost`) — the old behaviour remains and a warning naming the
route is logged, so an installation nobody has configured still sends a
working link. **Set the Domain setting if you have not.**

**Two things to know before you upgrade.** The host header is no longer taken
from `X-Forwarded-Host`: if you front PNLCS with a proxy that replaces the
`Host` header with an internal name and announces the public one in
`X-Forwarded-Host`, pass the public host instead — the client address, port,
scheme and prefix are still trusted from the proxy, which is what the setting
was there for. And the API's username+password sign-in now answers an account
that has a second factor with the same `Authentication failed` as a wrong
password; an integration that matched the old sentence sees a different one.

### Added

- **A VAT line-items table for custom invoice templates.** `{items}` now
  emits a nine-column table — number, item, quantity, unit, net price, VAT
  rate, VAT amount, net amount, gross amount — with its own style block and
  `.invoice-items` classes, so a template's CSS cannot flatten it. The values
  reuse `Invoice::lineTax()` and `TaxRule::taxShare()`, the VAT column prints
  the rate (`23%`) or the line's label (`zw.`, `np.`), and the headers are
  translated in every complete language. Long names wrap and a row is not
  split across pages (#336).
- **Conditional blocks in a custom invoice template.** `{?key}…{/key}`
  renders only when `{key}` has a value and `{!key}…{/key}` only when it is
  empty, nested, resolved before the values are substituted — so a value
  carrying braces is never read as a block. The template stays data: nothing
  in it is executed (#336).

### Changed

- Installing a theme takes a full administrator. A theme's views are compiled
  as Blade, so a theme zip is code; the upload sat behind `manage_settings`,
  which nobody reads as "may deploy code". Activating, downloading and
  deleting the themes already installed are unchanged, and the upload card is
  no longer drawn for roles that would be refused.
- Trusted proxy headers: the client address, port, scheme, prefix and the AWS
  ELB header, no longer the forwarded host.

### Fixed

- An invoice that is not taxed (`tax_mode = none`) keeps the four-column
  `{items}` table it had before, byte for byte, including having no style
  block of ours over the template's own CSS. The nine-column table would have
  printed three zero columns and a `0%` rate — which, where VAT registration
  is a legal claim, says something untrue — and would have changed the shape
  of every template already using `{items}` (#336).

### Security

- **Mail links took their host from the request** (reported by Sam Can and,
  independently, by Ertuğrul Keyvan). Reset, invitation and verification links
  are built from the configured address; `X-Forwarded-Host` is no longer
  trusted. Verification links already in customers' mailboxes keep working:
  both the relative and the absolute signature are accepted.
- **A password tried at the API was not effectively counted** (reported by
  Ertuğrul Keyvan). The throttle on `/api` is keyed on the API credential
  that was sent, and a username+password request sends none, so attempts from
  everywhere shared one bucket. Now five attempts a minute per username and
  address, cleared on success, answered with 429 and `Retry-After`;
  `ValidateLogin` allows ten per email and address and does not reset on a
  correct password. An account with a second factor answers exactly as a wrong
  password does, with the real reason logged for the operator.
- **Installing a theme ran code with `manage_settings`** (reported by
  Ertuğrul Keyvan). It takes a full administrator, as above. This is the same
  door as the invoice-template upload closed in #331.
- The 1.3.0 fix for an API request carrying a valid identifier and no secret
  was reported by Santosh Kumar Puppala; the credit was never written down.
  It is now, in SECURITY.md.

### Database changes

- None. No migration ships in this release.

### For theme and module authors

- `App\Support\MailLink::route()` and `MailLink::signedRoute()` build a URL
  from the configured address rather than the request. Any link that goes
  into a mail should use them; `MailLink::root()` returns the configured root
  or null.
- `InvoicePdfService` gains `plainItemsHtml()`, `itemsTableStyle()`,
  `unitNetPrice()`, `vatLabel()` and `lineAmount()`, all protected and
  overridable, and `merge()` resolves `{?key}` / `{!key}` blocks before it
  substitutes values.
- `SettingController::installTheme()` refuses a role that is not
  `is_full_admin` with a 403 before validation.

### Views a theme may override that changed

- `resources/views/admin/settings/appearance.blade.php` (the theme upload
  card is drawn only for a full administrator).

## 1.14.0 — 2026-10-29

A stable release, offered to every installation. It contains everything in
1.13.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#323, #330, #333),
[@hedon77](https://github.com/hedon77) (#328, #329, #331, #332),
[@pla0730484848-wq](https://github.com/pla0730484848-wq) (#321, #324, #325,
#326) and [@dualarrow](https://github.com/dualarrow) (#320, #334).

**The verification mail no longer signs anybody in.** Its link confirmed the
address *and* signed in whoever opened it, for 24 hours and as often as it was
opened. Customers forward that mail — they are told to look for "the code" and
the link is the only thing in it — so whoever received it was in the account
without a password. The mail now carries a **six-digit code** to type into the
page that asked for it, and the link only confirms the address: opened where
nobody is signed in, it confirms and sends the visitor to the sign-in page. If
you have customised the verification template, add `{verification_code}` to
it; a template without it still gets a working link (#333).

**A domain ordered with hosting kept the nameserver change from 1.13.0** — no
action needed, this is only a reminder that it landed there.

### Added

- **Additional IPv4 addresses, sold with a Proxmox VPS.** A new configurable
  option (*Additional IPv4 addresses*, `extra_ipv4`) on the product page, with
  a price per address; at most 16 per guest. The server's IPv4 pool hands them
  out under the same lock as the guest's own address, all or nothing, and each
  one gets a network card of its own (`net1`, `net2`, …) with no gateway, so
  the guest keeps a single default route. A customer can buy more later as an
  option upgrade: the addresses already held are kept, only the cards PNLCS
  added are removed when the number goes down, and a virtual machine is asked
  to restart so cloud-init reads them. The **Capacity** page gains an *IPv4
  pool* card showing every address with its use, service and client, and the
  admin VPS panel lists a guest's additional addresses with their card. Only
  offered where the product takes its address from the pool — a product on
  DHCP cannot sell an address the module would never give (#323, #321).
- **Ukrainian and Russian are complete.** Both languages now carry every
  group `lang/en` has: 1,543 texts that fell back to English in each of them
  are translated. Every placeholder, HTML tag and plural form was checked
  against the English (#326).
- **A language can be completed through Export and Import.** The export is
  built from the English key list, so it carries every text with an empty
  value where the language has none; before, a key the language did not have
  yet was simply absent and could not be filled in. **Export missing** gives
  only what is not counted as translated yet. A text kept the same as English
  on purpose can be ticked as such in the editor and then counts as
  translated, so a complete translation can reach 100%; an exported file
  carries those marks and import reads them back. Import now leaves out keys
  PNLCS does not have and names them instead of storing them silently
  (#330, #324).
- **A selectable invoice template.** Settings → General → Invoicing offers the
  built-in document or one you upload. The uploaded file is plain HTML whose
  `{placeholders}` — the invoice, the client, the company, the items table —
  are replaced when the PDF is made. It is data, not code: nothing in it is
  executed, and the vocabulary is listed on the settings page (#331).
- **The general settings page is split into tabs** — Company, Invoicing,
  Domains, Notifications, Security, Automation, SEO & tracking, Other —
  instead of twenty-two sections in one scroll. The form and its single Save
  button are unchanged. A link into a section opens the tab holding it, so the
  admin search still takes you straight to a setting, and the tab is recorded
  in the address so it can be shared (#332).
- **HRD joins the registrar balance watch.** The registrar now reports its
  partner balance in PLN, so it can be picked in Settings → Registrar balance
  and warn before renewals stop for want of funds (#329).

### Changed

- The active settings tab takes the installation's own colour
  (`--theme-primary`), so white-label branding applies to it.

### Fixed

- **The import mapper answered with a 500.** It passed its own problem list to
  the view as `$errors`, shadowing Laravel's error bag, and the admin layout's
  `$errors->any()` then failed on a plain array. The list is `$problems` now
  (#328).
- **Text in a custom invoice template is written as text.** A company called
  "Müller & Sohn", or a name holding a tag, went into the document as markup
  and could break the invoice around it. Every value is escaped; the three
  that are deliberately markup — the logo tag, the items table and the notes —
  are escaped as they are built, as is the KSeF number and QR tag.
- The admin VPS panel's list of additional addresses was written with text
  outside a translation call.
- German counts as fully translated again: the settings page's new *Domains*
  tab is written "Domains" in German too, as the Domain and Registrar labels
  above it already are, and it is listed as such.
- The addon renewal test expected a plain month step, which overflows a due
  date on the 31st into the month after next; a cycle is advanced without
  overflow, so the expectation now follows `BillingCycleHelper`.

### Security

- The verification link no longer signs anybody in (see above). The code is
  six digits from `random_int`, kept only as a SHA-256 hash together with a
  hash of the address it was sent to, compared with `hash_equals`, good for
  fifteen minutes, and used up by five wrong tries. Sending the mail again
  replaces it, a code sent to an address the login no longer has is refused,
  and the route sits in the signed-in group at ten tries a minute (#333).

### Database changes

- `dynamic_translations.same_as_english` (boolean, default false), migration
  `2026_10_28_000001_add_same_as_english_to_dynamic_translations` (#330).
- `2026_10_29_000001_email_verification_template_code` rewrites the
  verification template in every language **only** where the row still holds
  the text PNLCS shipped; a wording you wrote is left alone, and running it
  again changes nothing (#333).
- New settings: `InvoiceTemplate`, `InvoiceTemplateName` (#331); server
  setting `capacity_alert` keeps its meaning from 1.13.0.

### For theme and module authors

- `InvoicePdfService::merge()`, `placeholderVars()` and
  `customTemplatePath()`; the placeholder vocabulary is the keys of
  `placeholderVars()` (#331).
- `Ipv4Pool::holders()` and `Ipv4Pool::extras()`; `taken()` is built on them.
  `ProxmoxPlan::OPTION_KEYS` gains `extra_ipv4` and `ProxmoxPlan::MAX_EXTRA_IPV4`
  is 16. A service's additional addresses live in its module data as
  `pve_ipv4_extra`, with `pve_extra_nics` counting the cards PNLCS added (#323).
- `EmailVerificationController::CODE_MINUTES` and `CODE_ATTEMPTS`; the
  verification mail passes `{verification_code}` and `{code_minutes}` to a
  customised template; `EmailVerificationMail` takes the code as its last
  argument, so existing callers keep working (#333).
- `TranslationController::SAME_AS_ENGLISH` is the key an exported file uses
  for the texts kept the same as English (#330).
- `HrdRegistrar::getBalance()` returns the balance under `pln` (#329).

### Views a theme may override that changed

- `resources/views/admin/settings/general.blade.php` (tabs; the invoice
  template controls).
- `resources/views/client/auth/verify-email.blade.php` and
  `resources/views/emails/email-verification.blade.php` (the code).
- `resources/views/admin/config/languages/translations.blade.php` (Export
  missing, the *Same as English* tick and its marker).
- `resources/views/admin/config/server-capacity.blade.php` (the IPv4 pool
  card) and `resources/views/admin/products/partials/proxmox.blade.php`
  (the additional-addresses option).
- `resources/views/components/vps-panel.blade.php` (a guest's additional
  addresses).
- `resources/views/admin/whmcs-import/mapper.blade.php` (`$problems`).

## 1.13.0 — 2026-10-27

A stable release, offered to every installation. It contains everything in
1.12.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#294, #309 to #314,
#316 to #318) and [@pla0730484848-wq](https://github.com/pla0730484848-wq)
(#302, #303, #305 to #308, #315, #322).

**A domain ordered with hosting is now registered with the hosting's
nameservers.** Registration passed no nameservers before, so every registrar
module used its own (often the registrar's parking servers) and the site did
not open until the customer changed them. Now, in order: nameservers already
on the domain; those of the hosting server ordered with it (or, while the
server is not yet chosen, the ones every server of its group shares); Setup →
General Settings → **Default Nameservers**; and only then the module's own, as
before. Check your servers' nameservers and the defaults before updating
(#318).

**The reason typed when suspending a service is shown to the customer**, on
the service page and in the suspension email. Write it for the customer to
read (#309).

### Added

- **Prices that include tax, and tax switched off.** Setup → Tax
  Configuration has **Charge tax** (on by default; off adds no tax anywhere and
  keeps the rules) and **Prices include tax** (off by default; on, the price
  entered is what the customer pays and the tax is the part of it the rate
  accounts for, so 6.00 at 20% is 5.00 + 1.00). Each invoice keeps the mode it
  was issued with, so changing the settings later does not change an invoice
  already issued. The PDF, the client and admin invoice pages and KSeF all
  print the VAT rows from the same computation. With both switches at their
  defaults nothing changes (#312, #305).
- **Invoice each renewal separately.** Setup → General Settings → Invoices,
  off by default. On, each service (with its own addons and usage), each
  domain and each addon whose service is not renewing gets its own renewal
  invoice, so a customer can renew one server and let another lapse (#311,
  #302).
- **Proxmox capacity.** A **Capacity** page for each Proxmox server (next to
  Images) shows, per node, the CPU, memory and disk the guests have been given
  against what the node has, what PNLCS set up, what is used now, running and
  stopped guests, and this server's services by status. **Capacity alert (%)**
  on the server form (80 unless set, 0 = off): `pnlcs:proxmox-capacity` runs
  hourly and raises `server.capacity_high` once a day per node and resource
  when memory or disk given out passes it. CPU is shown but never alerts
  (#316, #303).
- **Search the admin list of services** by IP address, domain, username or
  service id. An IP address is matched whole against what the modules record
  (the Proxmox pool or reported address, Vultr's main IP, further addresses).
  The admin bar search uses the same rule, so it finds a server by its IP
  address too (#313, #308).
- **A suspension reason.** Suspend on the admin service page takes a reason
  (up to 255 characters). The customer reads it on the service page and in the
  suspension email; a billing suspension reads "Unpaid invoice"; with no
  reason the customer is asked to contact support. The email no longer calls
  every suspension an unpaid invoice (#309, #306).
- **Balance adjustments by staff** are listed under Billing → Transactions,
  with the date, client, credit added or deducted, amount, reason and the
  member of staff. They are kept apart from the transactions: no money moved,
  so they are not income (#310, #307).
- **A module installed through `pnlcs.json` may bring its own service
  provider** (`"provider"`), so a gateway's checkout pages, webhooks,
  migrations and scheduled tasks live in its folder and survive updates. A
  provider that fails is logged with the module's name and skipped (#317,
  #315).

### Changed

- **A paid order's servers are set up by a job** (`ProvisionOrderedService`).
  With a queue worker (`QUEUE_CONNECTION=database` and the scheduler) the
  checkout and the card payment's return answer at once. With the shipped
  `QUEUE_CONNECTION=sync` the setup still runs in the request, as before.
  Staff accepting an order by hand still wait and see the result. A second
  press of **Complete order** while the order is being placed no longer
  places it twice (#314).
- **Releasing an order held as fraud** makes its invoice payable again and
  switches back on the services the verdict suspended (only those). A part-paid
  invoice takes back the credit its cancellation returned and reopens part
  paid, so the payment is not counted twice; if that credit has been spent,
  the invoice stays cancelled for staff to settle (#294).

### Fixed

- **The client area named the Proxmox server a VPS runs on** in Server
  Information. A VPS now shows the customer the address of their own server;
  other services still show their server (#322).
- A **renewal test** expected a due date on the 31st to move into the month
  after next; the code correctly moves it to the last day of next month.

### Database changes

- `invoices.tax_mode` (nullable; null = tax added on top, as every existing
  invoice, `inclusive` or `none`), migration
  `2026_10_25_000002_add_tax_mode_to_invoices` (#312).
- New settings: `InvoiceRenewalsSeparately` (#311), `TaxEnabled`,
  `TaxInclusivePrices` (#312); server setting `capacity_alert` (#316).

### For theme and module authors

- `pnlcs.json` may name a `provider` class; `App\Support\GuardedProviders`
  registers and boots it, as it does an addon's (#317).
- `Invoice::lineTax()`, `Invoice::vatBreakdown()`, `Invoice::currentTaxMode()`
  and `TaxRule::enabled()`, `pricesIncludeTax()`, `taxShare()` and `taxOn()`
  (#312). A view that prints VAT rows should use `vatBreakdown()`.
- `Service::customerSuspensionReason()` (#309), `Service::matching()` (#313).
- `DomainHosting::serverNameservers()` and `DomainHosting::defaultNameservers()`
  (#318). Registration passes `ns1`…`ns5` and `nameservers` to the registrar
  module.
- Job `App\Jobs\ProvisionOrderedService` and `OrderService::provisionOrderedService()`
  (#314).
- Notification event `server.capacity_high`, command `pnlcs:proxmox-capacity`,
  route `admin.config.servers.capacity` (#316). `Credit::admin()` (#310).

### Views a theme may override that changed

- `resources/views/admin/config/servers.blade.php` (Capacity button, Capacity
  alert field) and the new `admin/config/server-capacity.blade.php`.
- `resources/views/admin/config/tax.blade.php` (the two tax switches).
- `resources/views/admin/config/transactions.blade.php` (balance adjustments).
- `resources/views/admin/invoices/create.blade.php`,
  `resources/views/admin/invoices/show.blade.php`,
  `resources/views/client/invoices/show.blade.php` and
  `resources/views/pdf/invoice.blade.php` (VAT rows from `vatBreakdown()`).
- `resources/views/admin/services/index.blade.php` (search, address under the
  domain) and `resources/views/admin/services/show.blade.php` (Suspend reason).
- `resources/views/admin/settings/general.blade.php` (Invoice each renewal
  separately).
- `resources/views/client/services/show.blade.php` (suspension notice; no
  Proxmox server name).
- `resources/views/emails/service-suspension.blade.php` (the reason).

## 1.12.0 — 2026-10-25

A stable release, offered to every installation. It contains everything in
1.11.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#288 to #293, #295 to
#300, #304) and [@pla0730484848-wq](https://github.com/pla0730484848-wq)
(#286, #287, #301, #305).

**Integrations using the API: a draft invoice now waits until it is
published.** `createinvoice` with `status=draft` used to mail the customer
the invoice, spend their credit balance on it and list it in their client
area. A draft now does none of that. `updateinvoice` with `status=unpaid`
publishes it: it is mailed and the balance applied, as for an invoice
created unpaid. If your integration creates drafts and never publishes them,
customers stop seeing them (#295).

**English text is read from `lang/en/*.php` only.** `lang/en.json` repeated
461 of those strings and, in English, took precedence over them, so an edit
to `lang/en/common.php` did not show in English. The update removes the file;
if you changed it yourself it is kept, and it keeps overriding. Two English
labels change: "Postcode" becomes "Postcode / ZIP" and "State" becomes
"State / Region" (#300).

### Added

- **Suspend only the services on the overdue invoice.** Setup → General
  Settings → Automation, off by default. Off, an invoice overdue past the
  grace period suspends every active service of the client, as before. On,
  only the services on that invoice are suspended: the service itself, its
  usage overage or one of its add-ons, so a late domain renewal no longer
  switches off the client's servers. Unsuspend on payment asks about the same
  debt, so a paid service comes back on while another invoice is still open
  (#291, #301).
- **A promotion can be limited to billing periods.** Both promotion forms have
  **Billing periods**; none ticked means every period, which is what every
  existing code keeps. A limited code is refused in the cart when no line is
  on one of its periods, and in a mixed basket and on renewals it comes off
  only the lines that are (#304).
- **Notification rules can be edited:** event, channel, recipient and the
  on/off switch, under the same checks as a new rule. They could only be
  added and deleted (#298).
- **An escalation rule's "Send notification on escalation"** raises the
  `ticket.escalated` event, which a notification rule can now pick. The
  switch was saved and never read (#296).
- **The customer's list of services shows each server's address** under the
  domain. The related-service pickers on the customer's and the admin's New
  Ticket pages, and the admin's ticket page, show it beside the domain. The
  address is what the module recorded (an address from the pool, the one the
  Proxmox guest last reported, Vultr's main IP); no server is asked (#289,
  #287).
- Menu entries for **Ticket Escalation Rules**, **Configurable Options** and
  **Mass Email**, which could be reached only by their address (#296).

### Changed

- **The admin top bar stays on one row** from 1280px up, with each count
  badge beside its icon. Between 1275px and 1599px the menu shows its labels
  without icons. The mobile menu is unchanged.

### Fixed

- **The VAT invoice for a paid proforma keeps the proforma's exchange rate
  and bulletin.** It was stamped with the rate of the day it was issued, so a
  customer billed in lira could get a legal invoice for a different lira
  amount from the proforma they had paid (#290).
- **Edit Client** has **Tax Exempt**, **Never suspend this client
  automatically** and **Group**. Billing reads all three, and none could be
  set once the client existed (#292, #305).
- **Client groups:** Add and Edit have **Never suspend this group's clients
  automatically** and **Never terminate this group's clients
  automatically**. Automatic suspension and termination read both, and no
  form set them (#293).
- **Network issues keep the server they affect.** The form has **Affected**,
  with your servers suggested, and customers see it on Network Status. There
  was no field, and the controller saved a key no column holds (#297).
- **Domain Pricing** has **Redemption Period (days, after grace)** for each
  extension. Domain sync and the renewal reminders count it, and it stayed 0
  because no form set it (#299).
- **Proxmox Test Connection** no longer says an existing vendor snippet is
  missing when the token has Datastore.AllocateSpace on the storage but not
  Datastore.Allocate: Proxmox lists snippets only to a token with Allocate.
  It now says the snippet could not be checked, and reports a problem only
  when AllocateSpace is missing too (#288, #286).

### Database changes

- `promotions.billing_cycles` (nullable; the periods, comma-separated),
  migration `2026_10_25_000001_add_billing_cycles_to_promotions` (#304).
- New setting: `AutoSuspendInvoicedOnly` (#291).

### For theme and module authors

- `lang/en.json` is gone; English strings come from `lang/en/*.php`. A JSON
  translation file that repeats a key of the group files fails the test
  suite (#300).
- `InvoiceService::publishDraft(Invoice $invoice)` issues a draft: it becomes
  unpaid, `InvoiceCreated` is raised and the client's balance is applied.
  `createInvoice()` holds all three back for a draft. The client area answers
  404 for a draft's page and PDF (#295).
- `Service::scopeOwingOverdue(int $graceDays)` and
  `SuspensionCommand::invoicedOnly()` (#291).
- `Promotion::billingCycles()`, `coversCycle()` and `cycleKey()` (#304).
- `Service::primaryIp()` gives the address the module recorded (#289).
- Notification event `ticket.escalated` (#296); route
  `admin.config.notification-rules.update` (PUT) (#298).
- `Client` makes `override_auto_suspend` fillable (#292).

### Views a theme may override that changed

- `resources/views/admin/clients/edit.blade.php` (Tax Exempt, Never suspend
  automatically, Group).
- `resources/views/admin/config/client-groups.blade.php` (the two
  exemptions).
- `resources/views/admin/config/domain-pricing.blade.php` (Redemption
  Period).
- `resources/views/admin/config/network-issues.blade.php` (Affected).
- `resources/views/admin/config/notifications.blade.php` (Edit Rule).
- `resources/views/admin/config/promotions.blade.php` (Billing periods).
- `resources/views/admin/layouts/app.blade.php` (three menu entries).
- `resources/views/admin/settings/general.blade.php` (Suspend only the
  services on the overdue invoice).
- `resources/views/admin/tickets/create.blade.php`,
  `resources/views/admin/tickets/show.blade.php`,
  `resources/views/client/tickets/create.blade.php` and
  `resources/views/client/services/index.blade.php` (the server's address).

## 1.11.0 — 2026-10-25

A stable release, offered to every installation. It contains everything in
1.10.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#279 to #285),
[@dualarrow](https://github.com/dualarrow) (#276) and
[@pla0730484848-wq](https://github.com/pla0730484848-wq) (#278).

**Automatic termination now ends only services suspended for non-payment.**
It used to take any service suspended long enough while the client owed some
overdue invoice, so a server staff suspended by hand (an abuse report, a
customer's request) was deleted with its data. It now takes only suspensions
automatic suspension made. A service suspended for non-payment with no reason
recorded is no longer terminated on its own either: end it by hand (#280).

### Added

- **Consolidated billing day.** Setup → General Settings → Invoices,
  **Consolidated billing day** (1–28, off by default): on that day each
  customer gets one invoice for everything renewing before the same day next
  month, plus the days set in **Raise renewal invoices (days before due)**,
  due after **Default payment due (days)**. Between billing days only what
  would otherwise be invoiced late is raised, such as a service ordered since.
  Off, nothing changes. If the billing day's run is missed (the server was
  down), that month's renewals are invoiced on their own days and the next
  billing day picks up from there (#285).
- **Promotions:** both promotion forms have **Start Date** and **Billing
  cycles discounted** (0 = no limit), and the Add form has **Applies to
  renewals as well**. Billing already read both; they could only be set in
  the database (#283).

### Changed

- **A customer cannot move onto a Panelica package that cannot hold what the
  account has.** The panel applies a plan's limits when something is created,
  not to what exists, so three apps stayed on a two-app package. A package
  that gives less than the account's plan does now is greyed out on the
  Upgrade / Downgrade page with what to remove first: apps, domains, email
  and FTP accounts, subdomains per domain and disk space, counted the way
  Panelica counts them. The move is refused through the API's
  `upgradeproduct` as well. Memory above a package is a warning, not a
  refusal. Staff can still change a service's product on its admin page
  (#276).
- **Rolling a VPS back to a snapshot asks for the server's name**, as a
  reinstall and a backup restore do, in the customer's panel and the admin's
  (#281).
- **A Panelica mailbox or database the panel refuses says why:** "limit
  reached" was shown for every refusal, including an API key without the
  scope. A limit keeps the translated message; anything else is shown as the
  panel worded it and logged (#282).

### Fixed

- **Proxmox with a token limited to a resource pool**, as Test Connection
  recommends: installing an image under Servers → Images, and creating a
  server from an ISO or a container, was refused with 403 on `/vms/<id>`.
  Proxmox checks tags on a new guest before it joins the pool, so with a pool
  set the tags are now written once the guest is in it (#278, #279).
- **Moving onto a product with managed resources** did not move the Panelica
  account onto that product's plan, while billing moved to the new product.
  The account now goes onto the product's own plan, as a new account does
  (#276).

### Security

- **The customer's VPS status named the Proxmox node** the server runs on,
  often the host's real name. It is now left out for customers; staff still
  see it (#284).

### Database changes

None. New setting: `ConsolidatedBillingDay` (#285).

### For theme and module authors

- A server module may implement
  `packageChangeProblems(Service $service, Product $newProduct): array`
  (`problems` and `warnings`, in words for the customer).
  `UpgradeService::packageFit()` asks it, and `requestProductChange()`
  refuses a package with problems (#276).
- `ServesVps::vpsShowsInfrastructure()` decides whether the status answer
  carries `node`; false unless a controller says otherwise (#284).
- `InvoiceGenerationService::billingWindow()` gives the last due date a run
  invoices and how far ahead that is (#285).
- API: `upgradeproduct` answers 422 when what the account has does not fit
  the new package, with what to remove in the message (#276).

### Views a theme may override that changed

- `resources/views/admin/config/promotions.blade.php` (Start Date, Billing
  cycles discounted, Applies to renewals as well).
- `resources/views/admin/settings/general.blade.php` (Consolidated billing
  day).
- `resources/views/client/services/upgrade.blade.php` (packages that do not
  fit, memory warnings).
- `resources/views/components/vps-panel.blade.php` (the server's name before
  a rollback).

## 1.10.0 — 2026-10-24

A stable release, offered to every installation. It contains everything in
1.9.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan) (#249 to #273) and
[@pla0730484848-wq](https://github.com/pla0730484848-wq) (#274, #275).

**Check your Domain setting after updating.** New installs were seeded with
`hosting.panelica.com` as Setup → General Settings → **Domain**, and that is
the address the scheduler's mail links to (invoice reminders, suspension
notices, renewal invoices). New installs now leave it empty, so those links
follow the address given to the installer (#252). If yours still says
`hosting.panelica.com` and that is not your shop, correct or clear it.
Nothing is changed for you.

**Integrations using the API:** `openticket` and `updateticket` now refuse
the priority `critical` (422). No screen and no escalation rule knew it, and
a critical ticket fell to Low on its next save from the ticket page. Send
`high` instead (#257).

### Added

- **Pay an invoice with a stored card.** While automatic payment is on, an
  open invoice lists the customer's stored cards, each with a **Pay with Visa
  •••• 4242** button above the gateway forms. The card is charged at once,
  the way automatic payment charges it: one attempt at a time, recorded once,
  and a bank that asks the cardholder to confirm is answered on the invoice
  page. A customer who switched automatic payment off can still pay this way,
  as they are paying now, not agreeing to be charged later. Add Funds invoices
  and payments for several invoices are paid with the form. The Stripe form's
  "keep this card" box says a new card is kept beside the one already kept
  (#272).
- **A product can keep its customers on it.** Setup → Products/Services, a
  product's **Upgrade packages** card has **Customers can move to another
  package**, ticked by default. Unticked, the Upgrade / Downgrade page offers
  no other package, a change asked from the client area or through the API's
  `upgradeproduct` is refused, and the service page leaves out Upgrade /
  Downgrade unless the product has configurable options to raise. Staff can
  still change a service's product on its admin page, and the packages ticked
  in the list are kept for when moving is allowed again (#275).

### Changed

- **The Upgrade packages list is a box per package** across the card, under
  each product group, scrolling when it is long. It was a narrow multi-select
  that cut names off and needed Ctrl/Cmd to choose several (#274).
- **General Settings checks what it saves:** a word in the SMTP port, a
  negative grace period or late fee, a time zone PHP does not know, an e-mail
  field that is not an address, or a mail type, SMTP security or late fee
  type the code does not handle is refused with the reason at the top of the
  form, and nothing from that save is stored (#253).
- **General Settings → Mail Type has Server default (.env)**, selected while
  no mail type is stored: mail then goes through the mailer in `.env`. Choosing
  it hands a stored choice back to `.env` (#250).
- **Three General Settings fields are gone** because nothing read them:
  Admin Login URL Prefix (the admin area is always `/admin`), Client Area
  Template (the client area follows the active theme) and Enable Online Order
  Form (the store was open whatever it said). Stored values are left as they
  are (#251).
- **Currencies:** the edit dialog's Set as Default box, which saving ignored,
  is gone (use **Make default** in the list) (#261), and so is the Name
  column, which repeated the prefix (#262).
- **The Client Sources report** counts clients referred by an affiliate and
  the rest; it grouped them by staff's private notes (#264).
- **A knowledge base article** is always given a category; the form no
  longer offers Uncategorized, which could never be saved (#258).
- **Annual Income and Daily Performance** have a year field (and a month
  for Daily Performance); their period could be changed only through the
  address (#266).

### Fixed

- **Saving General Settings changed the shop's default language** to the
  first one in the list: the form did not see the language the languages
  screen stores. It is selected now, and choosing another one there changes
  it the way the languages screen does (#249).
- **Saving General Settings for any reason moved mail from `.env` to PHP
  Mail**, so an install sending through SMTP set in `.env` stopped sending
  (#250).
- **Making another currency the default** moved only the flag: the new
  default kept its old rate and every other rate stayed against the old one
  until the next rate update. Rates are now restated against the new default,
  and the TCMB bulletin details a restated lira rate no longer comes from are
  cleared (#260).
- **Tickets closed through the API** (`updateticket`, `mergeticket`) run the
  TicketClosed / TicketClose hooks, as tickets closed on screen do (#254).
- **Changing a VPS root password** runs the password hook, and the hook also
  runs under the name AfterModuleChangePassword (#255).
- **Ticket Departments** shows each department's ticket count; it showed 0
  (#256).
- **A notification rule can listen for a failed domain transfer**
  (`domain.transfer_failed`); the event was sent and nothing could subscribe
  to it (#259).
- **Reports:** Income by Product credited domain, addon and upgrade lines to
  an unrelated product whose service id matched (#263); Aging Invoices left
  out part-paid invoices and now shows what is still owed (#265).
- **A project created in the admin area** records who created it, which the
  Project Management addon lists as Assigned (#267).
- **`pnlcs:i18n-convert --dry-run`** no longer writes the translations table
  (#268).
- **`.env.example`** drops `MAIL_ENCRYPTION`, which nothing reads, and says
  what `MAIL_SCHEME` takes (#269). `CONTRIBUTING.md` lists every shipped
  module (#270), and the README points to the PNLCS Community (#273).

### Security

- **Staff signed in as a customer** (**Login as Client**) can no longer
  store a card, tick "keep this card", switch automatic payment on or off, or
  pay with the customer's stored card. Each of these is the cardholder's own
  consent, and it was recorded under the customer's name. Staff can still see
  the cards and pay an invoice with the gateway form; a stored card is charged
  on staff's initiative with **Charge card now** on the invoice in the admin
  area, which keeps to the customer's automatic-payment choice (#271).
- **The Client Sources report printed staff's private notes about clients**
  to anyone who can open reports (#264).

### Database changes

- New column `products.allow_upgrades` (boolean, default true): migration
  `2026_10_24_000001_add_allow_upgrades_to_products`. Every existing product
  allows moving, as before (#275).
- New installs seed the `Domain` setting empty (#252).
- Choosing Server default (.env) deletes the `MailType` setting (#250).
- Making another currency the default rewrites the other currencies' rates
  and empties `ExchangeRateSource`, `ExchangeRateKind`, `ExchangeRateDate` and
  `ExchangeRateBulletin` (#260).
- `AdminDir`, `ActiveClientAreaTemplate` and `OrderFormDisplayedOn` are no
  longer written; stored values stay (#251).

### For theme and module authors

- `App\Support\Impersonation::active()` says whether staff are signed in as
  the customer (#271).
- `AutoChargeService::payNowWith(Invoice, PaymentMethod)` charges a stored
  card the customer picked; route `client.invoices.pay-with-card` (POST)
  (#272).
- `UpgradeService::canMoveTo()` is false for every package when the
  product's `allow_upgrades` is off (#275).
- `AbstractReport::periodFilter()` returns `'year'`, `'month'` or `null`; it
  is not on `ReportModuleInterface`, and the report page asks for it only
  when a report has it (#266).
- Hooks: `AfterModuleChangePassword` runs beside `AfterModulePassword`, and
  both run for a VPS root password (#255); `TicketClosed` / `TicketClose` run
  for tickets closed through the API (#254).

### Views a theme may override that changed

- `resources/views/admin/config/currencies.blade.php` (no Set as Default
  box, no Name column).
- `resources/views/admin/config/knowledge-base.blade.php` (no
  Uncategorized).
- `resources/views/admin/products/edit.blade.php` (Upgrade packages).
- `resources/views/admin/reports/show.blade.php` (year and month fields).
- `resources/views/admin/settings/general.blade.php` (errors, Mail Type,
  System Settings).
- `resources/views/client/invoices/show.blade.php` (Pay with a stored card).
- `resources/views/client/payment-methods/index.blade.php` (staff signed in
  as the customer).
- `resources/views/client/services/show.blade.php` (Upgrade / Downgrade only
  when something can be offered).

## 1.9.0 — 2026-10-23

A stable release, offered to every installation. It contains everything in
1.8.0. None of the changes below went out in a beta first. Thank you,
[@pla0730484848-wq](https://github.com/pla0730484848-wq) (#246 to #248) and
[@dualarrow](https://github.com/dualarrow) (#245 and the free order report on
the forum).

### Added

- **Product groups can be edited, hidden and deleted.** A group could only be
  created (#246). Each group on Setup → Products/Services now has **Edit**
  (name, headline, tagline, **Hidden**: a hidden group is left out of the
  store, and its products can still be ordered through a direct link) and,
  when it holds no product, **Delete**. A group with products is refused,
  because deleting a group in the database takes its products with it; a
  group whose deleted products are still named by past services is refused
  too, so hide it instead.
- **A gateway that is switched on but missing its keys says so.** Checkout
  leaves such a gateway out; its card under Setup → Payment Gateways now
  says **Not offered** and names the fields to fill in.

### Changed

- **A refused form says why on every admin page.** Most admin pages never
  printed the reasons a form was refused, so a save that did not go through
  looked as if nothing had happened: a Proxmox product whose save was refused
  over one of its fields read as "the group cannot be changed" (#247). The
  admin layout now lists the reasons a page does not print itself.
- **The product buttons say what they make:** **New Product** (it makes every
  kind of product, a non-hosting service included, as Type Other with no
  server module) and **Add Invoice Item**, a ready-made line for invoices you
  create by hand; the section listing those is **Invoice Items** (#248).
- **"Open app" opens the app on the customer's domain** when the app is
  pointed at one, and shows the server address under it for a domain that
  does not reach the server yet; without a domain it says how to use one.
  The mailed connection details do the same (#245).
- **A free order asks for no payment.** A cart of free products at no charge
  shows no payment step; after the order the customer goes to their services
  with "There was nothing to pay" (and that it is set up once reviewed, when
  the product is set up by hand), not to a paid invoice saying "Please
  complete payment".
- **The client page's unpaid total** is labelled Unpaid Invoices and is red
  only when something is owed; at zero it read as an "UNPAID" status.

### Fixed

- **A product set to Free with its prices left as the form starts them** (-1,
  not sold, on every cycle) could not be ordered: the store said "Contact us"
  and checkout said no billing cycle was chosen. Such a product is now sold
  as Free, and the store and order page say Free. Free products with 0 on
  chosen cycles keep exactly those.
- **The apps page on a phone:** a long app name ran under its status badge,
  and the domain picker cut off its button.
- **The apps page in German and Spanish** read as machine translation:
  "Offene Schale" and "Als Wurzel" for Open shell and As root, "Häfen" for
  Ports, "Concha abierta", "Punto aquí." and category names with HTML
  entities in them. Rewritten.
- **The server edit form** names the password field by server type, as the
  add form does (a Panelica server's API Key read "New password").

### Database changes

None.

### For theme and module authors

- `ModuleRegistry::missingGatewaySettings($module, $values)` lists a
  gateway's required settings that hold no value; `usableGateways()` uses it.
- `ContainerAccessDetailsMail` takes an optional `serverUrl`.
- The admin layout prints validation errors the page did not print; an admin
  view that prints its own is unchanged.

### Views a theme may override that changed

- `resources/views/admin/clients/show.blade.php` (the unpaid total).
- `resources/views/admin/config/gateways.blade.php` (Not offered and the
  missing fields).
- `resources/views/admin/config/servers.blade.php` (the edit form's password
  label).
- `resources/views/admin/layouts/app.blade.php` (the reasons a form was
  refused).
- `resources/views/admin/products/create-group.blade.php` (also the edit
  form, with Hidden).
- `resources/views/admin/products/index.blade.php` (group Edit and Delete,
  the button names).
- `resources/views/client/cart/checkout.blade.php` (no payment step for a
  free order).
- `resources/views/client/cart/configure.blade.php` (Free on a free product).
- `resources/views/client/cart/store.blade.php` (Free on a free product).
- `resources/views/client/services/hosting/containers.blade.php` (Open app on
  the domain, the phone layout).
- `resources/views/emails/container-access-details.blade.php` (the domain and
  the server address).

## 1.8.0 — 2026-10-23

A stable release, offered to every installation. It contains everything in
1.7.0. None of the changes below went out in a beta first. Thank you,
[@ertugrulkeyvan](https://github.com/ertugrulkeyvan), for all of them
(#220 to #244).

**Check your product addons after updating.** The addon pricing form said
"leave a cycle at zero to not offer the addon on that cycle", but 0 has
always sold the addon free on that cycle. An addon set up by that hint may be
on sale for nothing on some cycles: set those cycles to -1 (#236). Nothing is
changed for you.

### Added

- **A held or cancelled order can be put back to Pending** from its page
  (**Set back to Pending**), as the API's `pendingorder` already could: an
  order held by fraud screening by mistake no longer needs the API. As with
  the API, services suspended and the invoice cancelled when it was held stay
  as they are (#230).
- **How early renewal invoices are raised is a setting:** Setup → General
  Settings → Invoices, *Raise renewal invoices (days before due)*, 14 by
  default as before. It was always 14, whatever was configured. Set below the
  automatic charging lead time (3 days by default), a stored card is charged
  as soon as the invoice is raised (#231).

### Changed

- **Addon pricing:** a cycle takes -1 to withdraw the addon from it, and the
  hint says what 0 and -1 mean (#236).
- **The server form names the credential field each module reads:** API Token
  (cPanel), API Key (Plesk) and Login Key (DirectAdmin) on the second field;
  the error for a missing one names that field (#235).
- **A ticket department's address** is described as the address customers
  write to, used to import their mail, which is what it is; new installs seed
  the default departments without the project's own addresses (#237).

### Fixed

- **Promotions:**
  - a fixed-amount code was taken off in the cart and never on the invoice
    (#220);
  - "new customers only" never applied to a first order, "once per customer"
    counted the order being placed as a use, and "existing customers only"
    let a first order through. A code that is refused is no longer kept on
    the order, where renewals would have applied it later (#221).
- **Invoices:**
  - the lines of a paid, cancelled or refunded invoice can no longer be
    changed on its page (#222);
  - **Mark Paid** proposes what is still owed, not the total, and **Credit**
    pays from the client's credit balance; it used to mark the invoice paid
    and leave the balance untouched (#229);
  - a quote turned into an invoice no longer puts the quote's admin notes on
    the customer's invoice (#223);
  - an invoice no longer names a TCMB bulletin when the lira rate came from
    elsewhere, and only lira invoices carry one (#224).
- **Fraud screening** sends the order's amount in the shop's currency; it was
  always sent as US dollars (#225).
- **Servers and provisioning:**
  - a product without a server group skips disabled servers and those at
    their account limit (#226), and the domain check while ordering skips a
    disabled server too;
  - **Test connection** knocks on each panel's own port (HestiaCP, aaPanel,
    CyberPanel fell back to 22), tests Vultr at its API (#227), and fails on
    DirectAdmin's login page (#241);
  - a product saved with no package uses the module's default, and an older
    plan key still applies (#232); a Panelica package change reads the
    package the product page sets (#233); a product page whose panel cannot
    list packages keeps the saved one (#234);
  - Proxmox applies the IPv6 setting to KVM guests (#242); Plesk sends its API
    key in the header the XML API reads (#243); HestiaCP removes the user when
    the domain cannot be added, instead of marking the service active, and
    retries a taken username (#244);
  - the client service page shows live usage for HestiaCP and aaPanel too
    (#228).
- **KSeF:**
  - the verification QR points at the environment set in the addon (#238);
  - the seller address comes from General Settings (#239);
  - a number is recorded, printed and announced only once KSeF accepted the
    invoice (#240).

### Database changes

None. New installs seed the default ticket departments without an email
address (#237). New setting: `InvoiceDaysBeforeDue` (#231).

### For theme and module authors

- `AbstractServerModule::planFrom(array $config, array $keys)` returns the
  first key with a non-blank value; `getRemotePackage()` uses it (#232).
- `Order::currencyCode()` is the currency an order's amount is in (#225).
- `Promotion::isValidFor()` takes an optional order id to leave out, and
  `InvoiceGenerationService::applyPromotion()` an optional `placingOrder`
  (#221).
- `ConfigController::defaultServerPort()` holds the default port of each
  server type (#227).

### Views a theme may override that changed

- `resources/views/admin/config/addons.blade.php` (-1 allowed, new hint).
- `resources/views/admin/config/servers.blade.php` (credential labels).
- `resources/views/admin/invoices/show.blade.php` (locked lines, the amount
  Mark Paid proposes).
- `resources/views/admin/orders/show.blade.php` (Set back to Pending).
- `resources/views/admin/products/edit.blade.php` (the saved package stays
  selectable).
- `resources/views/admin/settings/general.blade.php` (the renewal lead time).
- `resources/views/client/services/show.blade.php` (live usage for every
  module that reports it).

## 1.7.0 — 2026-10-23

A stable release, offered to every installation. It contains everything in
1.6.1. None of the changes below went out in a beta first.

### Added

- **Closing a service asks what happens to its account on the server.** The
  status buttons on a service's page change the record in PNLCS only; the
  account on the server is ended with **Module Actions → Terminate**. A
  service marked Terminated with the status button and then deleted left its
  account, domain and apps running on the server with nothing billing them,
  and the same domain could not be ordered again: the order stayed Pending
  and nobody was told (#212). Now marking a service Terminated or Cancelled,
  or deleting it, while its account may still be on the server asks first:
  **Terminate on the server** (the default) removes the account there and
  then closes the record; **Keep the account on the server** closes the
  record only and writes that to the activity log. If the server refuses,
  nothing changes and you see its reason. For Panelica servers PNLCS asks the
  panel whether the account is still there, so a service already marked
  Terminated by hand is covered too, and so is an active service that was
  imported or added without linking its account. See
  [Ending a service](docs/guides/connect-a-server.md#ending-a-service).
  Thank you, [@dualarrow](https://github.com/dualarrow), for the report and
  the screen recording that showed it.
- **A domain already set up on your servers is refused while the customer
  orders**, with a sentence asking them to contact you, instead of an order
  that gets stuck (#212). A server that does not answer does not stop the
  order.
- **A setup that did not go through is visible.** The staff service page
  shows the server's reason and the next automatic retry; staff are notified
  when a setup on order placement fails (until now only a log line said so);
  and the customer reads that the setup is in hand and there is no need to
  order again, instead of a bare "Pending" (#212).
- **Panelica Licenses shows your margin in your own currency without a
  dollar currency on the site.** Panelica prices in US dollars; a site
  selling in euros or lira had to add a USD currency, which also put dollars
  in the store's currency menu, to see suggested prices and its margin. With
  no USD currency the page now uses today's market rate, from the providers
  of the automatic currency update, checked once a day, and says which rate
  it used. A USD currency on the site still wins, and nothing is asked while
  automatic rate updates are off (#213). Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).

### Changed

- **The status buttons on a service's page say what they do:** a line under
  them says they change the record only and points to Module Actions (#212).
- **The WHMCS migration guide describes Import WHMCS** (Utilities → Import
  WHMCS): what it imports (clients, services, domains), in which order, and
  what it leaves (products, invoices, transactions, tickets, settings). It
  still said PNLCS had no importer. See
  [Migrate from WHMCS](docs/guides/migrate-from-whmcs.md).

### Fixed

- **One stray character in a custom theme no longer breaks the styling of
  every page.** Only colours were checked when the theme was saved; a `;` or
  `}` in a font, size or shadow was printed as typed. Every token is now
  checked when it is saved, and a value saved before that is left out when
  printed. Values that work in CSS stay: `calc()`, font names in any script,
  and colour functions such as `oklch()`, `color-mix()` and `var()` (#215).
  Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Alerts in the dark client area are readable:** their text kept the light
  theme's dark colour on a dark background.

### Security

- **The KSeF private key is no longer printed in the addon settings page.**
  It is stored encrypted, but the page put it back, decrypted, into its form.
  Now it shows only that a key is set; a blank save keeps it (#217).
- **The ticket spam filter checks the customer's own address.** A request
  carrying an extra `email` field had another address checked, so a blocked
  customer could still open tickets and the per-hour limit could be stepped
  around (#218).
- **Company Lookup answers only while the addon is on.** Its endpoint kept
  querying the registers with the operator's keys after the addon was
  switched off (#216).
- **A custom theme value can no longer end the `<style>` block it is printed
  in** (#215).

Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan), for #213 and
#215 to #218.

### Database changes

None.

### For theme and module authors

- Two optional server-module methods, listed in
  [Writing a module](docs/developer/modules.md#optional-capabilities):
  `accountOnServer(Service): ?bool` (is the account still on the server;
  staff are asked before closing a record whose account is there or cannot
  be checked) and `domainHostedOn(Server, string $domain): ?bool` (refuse an
  order for a domain already on the server). The Panelica module has both.
- `App\Services\ServerAccount` and `App\Services\HostedDomainCheck` answer
  those questions for the core.
- `App\Services\ExchangeRateService` (`rates()`, `rate()`) gives market
  rates from the providers `pnlcs:currency-update` uses; the command now uses
  it.
- An addon configuration field can be `'secret' => true`: the settings page
  never shows its value, and a blank save keeps it.
- `ThemeService::isValidTokenValue()` decides whether a theme token value is
  one CSS value. A theme's `theme.json` value it refuses is left out of the
  page; every built-in theme passes.

### Views a theme may override that changed

- `resources/views/admin/config/addon-output.blade.php` (a secret field is
  shown empty).
- `resources/views/admin/panelica-licenses/index.blade.php` (the market rate
  note).
- `resources/views/admin/services/show.blade.php` (the question before a
  record is closed, the status buttons' hint, a setup that did not go
  through).
- `resources/views/client/layouts/app.blade.php` (dark alert text colours).
- `resources/views/client/services/show.blade.php` (the setup-in-hand note).

## 1.6.1 — 2026-10-21

A stable release with fixes, offered to every installation. It contains
everything in 1.6.0.

### Fixed

- **When staff change an account's email address, the customer signs in
  with the new one.** On the client's edit page (and with the API's
  `updateclient`) the client record changed, but the customer kept signing in
  with the old address and saw it on their profile, and no screen could
  change it (#210). Now the login that signed in with the old address moves
  to the new one: the new address is asked to confirm itself, and the old
  address is told that the change was made by staff. A login on another
  address (an invited user, a login imported from WHMCS) keeps it, and an
  address another login already signs in with is refused before anything is
  saved. See [Client logins](docs/guides/client-logins-and-permissions.md).
  Thank you again, [@dualarrow](https://github.com/dualarrow).
- **A password set by staff for an account with no login yet** opens the
  login on the address the account is saved with, not the one it had before
  the save.

### Security

- **The API's `updateuser`** changing a login's email address now asks the
  new address to confirm itself and tells the old address, as the other ways
  of changing it do. Before, it did neither.

### Database changes

None.

### For theme and module authors

- `App\Services\ClientLoginEmail` moves the login that signs in with an
  account's address when the address changes.
- `App\Mail\LoginEmailChangedMail` takes `byStaff` for a change made by
  staff.

### Views a theme may override that changed

- `resources/views/emails/login-email-changed.blade.php` (receives
  `$byStaff`).

## 1.6.0 — 2026-10-21

The stable release, offered to every installation. It contains everything in
1.5.1-beta.1, 1.6.0-beta.1, 1.6.0-beta.2 and 1.6.0-beta.3 (below), and the
changes listed here, which were made after 1.6.0-beta.3. There is no 1.5.1:
its fixes are in this release.

### Changed

- **The Panelica Licenses page is "Panelica" in the admin menu.** Not yet
  connected, the page explains how selling works and starts where somebody
  without a partner key starts: **Apply to become a partner** opens the
  partner application at Panelica; once approved, you create an API key in
  the partner portal and connect it under **Already a Panelica partner?**.
  See [Sell Panelica Licenses](docs/guides/sell-panelica-licenses.md).

### Fixed

- **A customer can change their email address on My Profile again.** Typing
  a new address never opened the current password field, and the field could
  not be typed into, so the change could not be saved; broken since 1.3.0
  (#210). Thank you, [@dualarrow](https://github.com/dualarrow), for the
  clear report.
- **Add funds** shows the amount in the shop's currency while the customer
  types; the conversion never ran since it was added in 1.3.0.

### Security

- **A refused new password no longer changes the sign-in address.** When a
  customer changed their email address and set a password they had used
  recently in the same save, the password was refused but the new address
  was kept, without asking the new address to be verified and without
  telling the old one. Nothing is saved now until every check has passed.

### Database changes

None besides those of the betas below.

### For theme and module authors

- A view that extends a layout keeps everything inside its sections. Markup
  written after the last `@endsection` is printed before the layout's
  `<!DOCTYPE html>`: the page opens in quirks mode and its scripts run before
  the page exists. A test now checks the core, theme and module views.

### Views a theme may override that changed

- `resources/views/client/account/profile.blade.php` (its scripts are in the
  `scripts` section). A theme with its own copy of this view should move the
  scripts after `@endsection` into `@section("scripts")`, or its customers
  cannot change their email address.
- `resources/views/client/funds/index.blade.php` (the same).
- `resources/views/admin/panelica-licenses/index.blade.php` (the partner
  application comes first when no partner account is connected).

## 1.6.0-beta.3 — 2026-10-21

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). It contains everything in 1.6.0-beta.2.

### Added

- **Your own install link on the Panelica Licenses page.** A general install
  command at your own address (`curl -sSL https://<your site>/setup | bash`)
  to publish on your website: it runs your Panelica partner install link
  without showing it, and the server it installs is yours at Panelica. The
  link's code at Panelica can be changed on the same page; the next install
  uses the new code at once. See
  [Sell Panelica Licenses](docs/guides/sell-panelica-licenses.md).
- **Servers installed with your link** and **Your licenses at Panelica** on
  the Panelica Licenses page: every server Central saw installed with your
  link (whether it was tied to you, its license, the order it belongs to) and
  every license of your partner account, sold from this site or not, with the
  service here it belongs to.

### Changed

- **Sold from this site** is the new name of the Panelica Licenses page's list
  of the licenses sold here, beside the new list of every license of the
  partner account.

### Fixed

- **Check installs now** on the Panelica Licenses page no longer answers with
  a server error.
- **Switching the Panelica Licenses module off** under **Setup → Modules**
  now hides its menu entry and page, stops the install commands and the
  five-minute job. Before, the module kept working.

### Database changes

None.

### For theme and module authors

- `Modules\Servers\PanelicaLicense\PanelicaLicenseModule::enabled()` tells
  whether the module is switched on.

### Views a theme may override that changed

- `resources/views/admin/layouts/app.blade.php` (the Panelica Licenses menu
  entry is left out while the module is switched off).
- `resources/views/admin/panelica-licenses/index.blade.php` (receives `$link`,
  `$generalCommand`, `$installs`, `$centralLicenses`, `$serviceByLicense` and
  `$serviceByRef`).

## 1.6.0-beta.2 — 2026-10-21

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). It contains everything in 1.6.0-beta.1. Most of
it came from [@ertugrulkeyvan](https://github.com/ertugrulkeyvan): thank you
for seventeen pull requests (#193 to #209).

### Added

- **Sell Panelica licenses.** A new **Panelica Licenses** page in the admin
  area's top menu, for staff who manage products. Connect your Panelica
  partner account with its API key, create a product for each Panelica plan in
  one click at your own price (your partner cost, Panelica's list price and
  your margin are shown beside it), and see your partner balance and every
  license sold. A customer who buys one gets an install command at your own
  address (`curl -sSL https://<your site>/setup/<reference> | bash`); once
  their new panel starts its trial, the license is bought from your partner
  balance by itself and shown on their service page. Each paid renewal buys
  the next period; suspending, unsuspending and terminating the service do the
  same to the license. Nothing is bought for an order nobody installs. See
  [Sell Panelica Licenses](docs/guides/sell-panelica-licenses.md).
- **Knowledge base and announcements in more than one language.** Articles,
  categories and announcements take a translation for every active language;
  visitors read their own language where one is written, the default text
  otherwise (#201, #203).
- **The knowledge base search box searches**, in the visitor's language
  (#202).
- **Retry registration** on the admin domain page, for a paid domain the
  registrar refused (#197).
- **"Keep this card"** when paying an invoice by card with Stripe while
  automatic payment is on, so the next invoice can be charged by itself
  (#209).

### Changed

- **Admin reports** read in the admin's language: titles, descriptions,
  columns and the CSV header (#208).
- **Statuses on the admin screens** are shown in the admin's language (#205).
- **The Panelica module's messages** to customers on the hosting tools are in
  their language (#199).
- **A domain order asks for the registrant's phone number** when the account
  has none, wherever the seller is: registries require one (#196).
- **Panel sign-in** uses the server's name when the panel gives its public IP
  and the name points at it, so the browser does not stop at a certificate
  warning (#200).
- **Spanish** has every new text of this release.

### Fixed

- **A fresh install's first save of the General settings** no longer turns off
  every email; the test email button says when an email was not sent (#194).
- **PHP mail under SELinux** on AlmaLinux and Rocky: the installer sets what
  sendmail needs (#195).
- **The Updates page** no longer offers the release already installed, and
  its beta badge can be read (#193).
- **A client's billing summary** counts their invoices; it showed 0 for
  everyone (#198).
- **Rate limits**: each limited route keeps its own count, so polling the VPS
  page no longer uses up the Reinstall button's (#204).
- **A terminated service hands its stock unit back** (#206); a service that
  had already ended does not end again (no second unit, no second email).

### Database changes

- New tables `kb_article_translations`, `kb_category_translations` and
  `announcement_translations` (additive; nothing existing changes).
- Settings `panelica_partner_api_key` (encrypted) and
  `panelica_partner_central` are written only when a partner account is
  connected.

### For theme and module authors

- **Server modules may offer more**, all optional (`docs/developer/modules.md`):
  `renew(Service)` for a paid period at a vendor (#207; a refusal is now also
  queued and retried); `clientAreaPanel()` / `adminAreaPanel()` for the
  module's own section on the service pages; `customFunctions()` buttons on
  the staff page and `clientFunctions()` buttons for the customer (run through
  the new route `client.services.module-function`); `servicePageHides()`;
  `isProvisioned()`; `emailMergeFields()`; and `needsServerRecord(): false`
  for a module that keeps its account elsewhere.
- New hook `AfterRegistrarRegistrationFailed` (`domain`, `domainid`, `error`)
  (#197). `ModuleActionFailed` can carry the action `renew`.
- The `throttle` middleware alias is `App\Http\Middleware\ThrottleRequests`,
  which counts per route; named limiters such as `throttle:api` are
  unchanged (#204).
- New public route `setup/{reference}` (32 letters and digits) for the
  license install command, and a scheduled command `pnlcs:panelica-licenses`
  every five minutes that does nothing until a partner account is connected.
- `App\Support\ContentTranslations` saves translations of operator-written
  content; `admin/partials/translation-fields` is its form fold.
- `report_text()`, `status_label()` helpers (#208, #205).

### Views a theme may override that changed

- `resources/views/client/services/show.blade.php` (receives `$modulePanel`
  and `$showServerDetails`; the server details panel is left out when the
  module hides it).
- `resources/views/client/kb/index.blade.php` (receives `$searchQuery`).
- `resources/views/client/partials/billing-address-fields.blade.php` (reads
  `$needsPhone` and `$showPhone`).
- New: `client/services/partials/panelica-license.blade.php`.

## 1.6.0-beta.1 — 2026-10-15

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). It contains everything in 1.5.0 and in
1.5.1-beta.1. The next stable release is 1.6.0, with 1.5.1-beta.1's fixes
in it; there will be no 1.5.1.

### Added

- **One command on a fresh server.** On Ubuntu 22.04 or 24.04, Debian 12 or
  13, AlmaLinux 9 or Rocky Linux 9,
  `curl -fsSL https://raw.githubusercontent.com/Panelica/pnlcs/main/install.sh | sudo bash -s -- --domain billing.example.com`
  installs nginx, PHP 8.4 and MySQL or MariaDB, downloads the newest release
  and checks its signature, creates the database, and sets up nginx, the
  scheduler, the firewall and SELinux; then the install wizard asks for your
  administrator account. It stops before changing anything on a server that
  already has PNLCS. See [Install on your own server](docs/install/native.md#one-command).
- **Installing without a command line.** The release package, extracted on a
  web host and opened in the browser, starts the install wizard, which writes
  `.env` itself. A copy that is already set up is never touched. See
  [Inside a hosting-panel account](docs/install/hosting-panel.md).
- **The install wizard in five languages**: English, Turkish, German, Polish
  and Chinese. It opens in the browser's language when it is one of them,
  has a language switch at the top, and offers the language it was run in as
  the default on its last step. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).

### Changed

- **Install wizard, database step:** the settings are tried before they are
  saved, so a wrong password comes back on the form with the database's
  reason instead of being written to `.env`. The tables are then created on a
  page of their own with a progress bar, a few seconds at a time, so a web
  server's 60-second limit can no longer cut the step off. A step that was
  interrupted carries on where it stopped, and a database whose tables were
  only half made is no longer taken for a finished one.
- **The wizard's last page** shows the cron line the scheduler needs, with the
  installation's own path.
- **Client area, public pages and emails:** the last English texts a
  customer could read are translated: a stored card's last digits, the
  two-factor QR code's text, the logo's text (now the company's name), an
  announcement's date and time, the "Soon" badge on a service's tools, the
  CSR field's hint, the dark-mode button and a mass email's greeting. Thank
  you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **My Account** says that only the languages active under **Setup →
  Languages** are offered there, with a link to that page.
- **Spanish** has every new text of this release.
- **The README's Docker quick start** uses image 1.5, with named volumes for
  the database and the installation.

### Fixed

- **An uploaded release package** answered the install wizard's first page
  with an error ("No application encryption key has been specified"): the
  package has no `.env`.

### Database changes

- None.

### For theme and module authors

- New view `install/migrate`, the progress page of the database step.
  `install/finish` receives `$path`: the installation's directory, or
  `/path/to/pnlcs` for anyone but the installer. `install/app` receives
  `$locales`, the languages offered as the default (code => name).
- The wizard's routes run the new `App\Http\Middleware\InstallLocale`, which
  sets the wizard's language; every other page keeps `SetLocale`.

### Views a theme may override that changed

- `resources/views/admin/settings/my-account.blade.php`.
- `resources/views/client/account/payment_methods.blade.php`,
  `client/announcements/show.blade.php`,
  `client/auth/enable-two-factor.blade.php`, `client/auth/login.blade.php`,
  `client/layouts/app.blade.php`, `client/services/show.blade.php`,
  `client/ssl/configure.blade.php`.
- `resources/views/emails/bulk-mass.blade.php`,
  `sections/navigation.blade.php`.
- `resources/views/install/admin.blade.php`, `install/app.blade.php`,
  `install/database.blade.php`, `install/finish.blade.php`,
  `install/layout.blade.php`, `install/requirements.blade.php`.

## 1.5.1-beta.1 — 2026-10-13

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). It contains everything in 1.5.0.

### Fixed

- **Spanish showed about 98%** under **Setup → Languages** although it has
  every text: 110 texts were the same as in English. 70 of them are written
  that way in Spanish too (Total, General, Error, Manual, PayPal, Laravel)
  and are now listed as such, as for German, Polish, Turkish and Chinese;
  the other 40 were still English and are translated ("Weak", "Resolved",
  "Default", "Balance", "Qty" and others). Spanish shows 100%.
- **Spanish:** nine messages called a quote "Cita" (an appointment); they
  say "Cotización", as the menus and pages do.

## 1.5.0 — 2026-10-13

The stable release, offered to every installation. It contains everything in
1.5.0-beta.1 and 1.5.0-beta.2 (below), and the changes listed here, which
were made after 1.5.0-beta.2.

### Added

- **Charge in the invoice's billing currency** for Stripe, Mollie and PayPal,
  off by default (each gateway's settings under **Setup → Payment
  Gateways**). A customer billed in their own currency (**Setup →
  Currencies**) is charged the amount the invoice shows, at the invoice's own
  rate, instead of the shop currency converted by their bank. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Free subdomains for hosting orders** (**Setup → General → Domains**): a
  hosting order can take a name under one of the shop's own domains, such as
  `yourname.example-sites.com`, instead of a domain of its own. Reserved
  names (`www`, `mail`, `ns1`, `autodiscover`, `admin` and more, or your own
  list) and names another service already has are refused. The parent domains
  need a wildcard DNS record; see [Selling domains](docs/guides/sell-domains.md).
  Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **The shop's social media profiles** (**Setup → General → Search engines
  and sharing**): X, Facebook, Instagram, LinkedIn, YouTube, TikTok, Threads
  and Medium. The default home page footer links to them and the home page
  names them to search engines; nothing is added until a profile is set.
  Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **aaPanel server module** for Sub aaPanel accounts: create, suspend,
  unsuspend, terminate, password and package changes, disk and bandwidth
  usage, and **Login to panel**. It needs aaPanel Pro with Sub aaPanel
  installed; see [aaPanel hosting accounts](docs/modules/aapanel.md). The
  connection test, the package list and an unlicensed panel's refusal were
  checked on aaPanel 8.0.6 with Sub aaPanel 3.0.4; account changes have not
  yet been run against a licensed panel. Thank you,
  [@Alex9001](https://github.com/Alex9001).
- **Panelica mail certificate help:** when the certificate for a customer's
  mail host could not be issued, their email page lists the DNS records it
  needs and offers to try again. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Spanish** has every text of the language files, addressing the reader as
  "usted". Thank you, [@wmedia](https://github.com/wmedia).
- **German** client area and email texts, and all 32 email templates, from
  Dejan Wolf (WHOST, Austria), in the formal "Sie" the German translation
  uses.

### Changed

- **Email templates in a new language** start from the templates shipped for
  it (German and Polish) instead of copies of the English ones.
- **Panelica mail host:** mail apps are told `mail.<customer's domain>`, the
  name the panel's certificate is for, or the host name the panel gives the
  certificate; before, they were told a name built from the server's
  hostname. The first mailbox of a domain asks the panel for that
  certificate when it has none. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Panelica "Login to panel"** opens the panel by the server's host name
  when the panel runs behind NAT, instead of an internal address the browser
  cannot reach. Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **The language in the address:** links in the core views and the flavor
  and aurora themes carry the page's language, so no redirect is needed; the
  language switcher adds `?lang` only on the way back to the default
  language; a file at the root (`/sw.js`, `/manifest.json`, a verification
  file) keeps one address in every language. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Admin screens:** about 100 texts on 37 admin screens that showed English
  in every language are translated. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Updates:** when an update stops because the container runs an older
  `panelica/pnlcs-runtime` image, the page and `pnlcs:update` also say how
  Panelica replaces it (Docker Manager → **Update to** the new tag).

### Fixed

- **iyzico:** an invoice billed in lira is charged the lira amount the
  invoice shows, not today's conversion of it. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Hosting tabs:** when the hosting control panel does not answer, the
  customer gets a message instead of a "Server Error" page; after a form the
  panel may already have carried out, they are told to check before trying
  again. Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Products:** a product or product group named like an existing one gets
  an address of its own (`vps-s-2`) and can be ordered; before, its order
  link opened the other product or gave a 404, and a second group with the
  same name could not be saved. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Products:** saving a product that has no module no longer gives it
  Panelica's default limits, so the price list no longer shows resources
  nobody chose. Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Automation status:** the page lists the scheduled tasks (it showed none),
  and on the Docker image it says the scheduler already runs inside the
  container instead of asking for a host cron line. The cron note says
  "every minute", which is what the line does.
- **Updates:** a check or update request that the scheduler picked up but
  that never finished no longer leaves the page waiting for ever; it says the
  request was lost, also on a page that was kept open. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Search engines and sharing:** a page that writes its own sharing tags,
  such as a blog post, no longer gets a second set from the layout. Thank
  you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).

### Security

- **PayPal:** a capture is credited only in the currency the shop charges in,
  or the invoice's billing currency when that option is on. Before, a capture
  of 100 in a currency worth far less than the shop's (100 HUF against a
  100.00 USD invoice) could mark the invoice paid. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Two-factor setup** draws its QR code on the server. The setup address,
  which carries the shared secret, is no longer sent to an outside QR
  service. Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).

### Database changes

- `2026_10_10_000001_ship_translated_email_templates`: a German or Polish
  email template that you have not made your own and that is still exactly
  the English text gets the shipped translation, its subject and its message
  each on their own. A field you wrote yourself stays.
- `2026_10_12_000001_give_products_with_a_shared_slug_their_own`: a product
  whose slug is empty or already used by an older product gets one of its own
  (`vps-s-2`, `vps-s-3`), so its order address changes; the oldest keeps its
  slug, and every other product is untouched.

### For theme and module authors

- `social_profiles()` returns the profiles that are set (network => address);
  the new partial `partials/social-links` draws them as icon links.
- A page that writes its own sharing tags sets `@section('seo_own', '1')`;
  the layout then prints neither `partials/seo-meta` nor
  `partials/locale-alternates` for it. [Themes](docs/developer/themes.md)
  lists the sections the layout reads.
- Write links as `url('/path')`, not as plain paths, so they keep the page's
  language when the language is in the address.
- The two-factor setup views receive `$qrImage`, an SVG data URI; `$qrUrl`
  is still passed, so an overriding view keeps working until it switches.
- New server module `aapanel` (`modules/Servers/AaPanel`).

### Views a theme may override that changed

- `resources/views/admin/affiliates/show.blade.php`,
  `admin/auth/enable-two-factor.blade.php`, `admin/calendar/index.blade.php`,
  `admin/clients/edit.blade.php`, `admin/clients/show.blade.php`,
  `admin/config/addon-output.blade.php`, `admin/config/automation.blade.php`,
  `admin/config/billable-items.blade.php`, `admin/config/bundles.blade.php`,
  `admin/config/custom-fields.blade.php`,
  `admin/config/domain-pricing.blade.php`, `admin/config/gateways.blade.php`,
  `admin/config/notifications.blade.php`, `admin/config/promotions.blade.php`,
  `admin/config/servers.blade.php`, `admin/config/ticket-escalation.blade.php`,
  `admin/config/ticket-spam.blade.php`, `admin/config/updates.blade.php`,
  `admin/domains/index.blade.php`, `admin/domains/show.blade.php`,
  `admin/invoices/create.blade.php`, `admin/invoices/show.blade.php`,
  `admin/layouts/app.blade.php`, `admin/logs/module.blade.php`,
  `admin/orders/show.blade.php`, `admin/products/create.blade.php`,
  `admin/products/create-group.blade.php`, `admin/products/edit.blade.php`,
  `admin/projects/create.blade.php`, `admin/projects/edit.blade.php`,
  `admin/projects/index.blade.php`, `admin/projects/show.blade.php`,
  `admin/quotes/create.blade.php`, `admin/quotes/edit.blade.php`,
  `admin/quotes/show.blade.php`, `admin/reports/show.blade.php`,
  `admin/settings/appearance.blade.php`, `admin/settings/general.blade.php`,
  `admin/ssl/show.blade.php`, `admin/whois.blade.php`.
- `resources/views/client/auth/enable-two-factor.blade.php`,
  `client/cart/configure.blade.php`, `client/layouts/app.blade.php`,
  `client/services/hosting/email.blade.php`,
  `client/services/show.blade.php`, `client/tickets/create.blade.php`.
- `resources/views/errors/403.blade.php`, `errors/404.blade.php`,
  `errors/500.blade.php`, `partials/locale-alternates.blade.php`,
  `partials/seo-meta.blade.php`, `sections/domain-search.blade.php`,
  `sections/footer.blade.php`, `sections/hosting-plans.blade.php`,
  `sections/navigation.blade.php`, `sections/styles.blade.php`,
  `sections/topbar.blade.php`, `sections/vps-plans.blade.php`.
- `themes/aurora/views/sections/hero.blade.php`,
  `themes/aurora/views/sections/navigation.blade.php`,
  `themes/flavor/views/client/layouts/app.blade.php`,
  `themes/flavor/views/sections/footer.blade.php`,
  `themes/flavor/views/sections/navigation.blade.php`.

## 1.5.0-beta.2 — 2026-10-10

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). It contains everything in 1.5.0-beta.1. After
seven days without a regression the same commit becomes 1.5.0 for everyone.

### Added

- **Product mapping in the WHMCS importer.** The services mapper maps each
  WHMCS product to a PNLCS product; an unmapped one is still matched by name.
  Two services on the same domain (hosting and e-mail, a VPS and its
  maintenance) are imported as two services, and each client gets a note
  listing their WHMCS services, so the result can be checked against the
  source. A re-import updates the services 1.4.0 imported instead of copying
  them. Thank you, [@hedon77](https://github.com/hedon77).
- **The language in the address**, off by default (**Setup → Languages →
  Settings**). The default language keeps today's addresses; every other
  active language is served under its code (`/en/client/store`), so search
  engines can index every language and a shared link opens in the language it
  was copied in. Social sign-in and the e-mail confirmation link keep their
  own addresses. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Search engines and link previews** (**Setup → General → Search engines
  and sharing**): a description on every client-facing page, Open Graph and X
  card tags so a shared link shows a title, text and image, and a sitemap at
  `/sitemap.xml` that updates itself. `/robots.txt` can be edited there once
  the shipped `public/robots.txt` file is removed; while the file is there,
  the web server answers with it as before. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Tracking codes and a cookie consent bar** (**Setup → General → Tracking
  and cookie consent**): a Google Tag Manager container with Google Consent
  Mode v2, so ads and analytics wait for the visitor's consent, a consent bar
  where "necessary cookies only" is as easy as "accept", and code for the
  head and the end of every page. Nothing is added to a page until something
  is set. Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **A number format per currency** (**Setup → Currencies**): `1,234.56`,
  `1.234,56`, `1 234,56` or `1234.56`. Every currency keeps `1,234.56` until
  you choose otherwise; the cart's running totals follow the format too.
  Thank you, [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **A promotion code in a link**: any page opened with `?promo=CODE` (or
  `?promocode=CODE`, as WHMCS links write it) remembers the code, and the cart
  applies it once it holds a product the code is for. Every promotion rule
  still applies, and a code the customer typed is never replaced. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).

### Changed

- **Translations.** The progress under **Setup → Languages** counts a text as
  translated only when it is no longer the English text, and **Translate
  missing** now also translates texts still in English (names that stay the
  same, such as Stripe, are not sent again). About 460 texts of the client
  hosting pages, the e-mail setup guide, the SSL page and the home page's apps
  section were missing in German, Polish and Chinese; they are translated,
  with a few German machine-translation mistakes corrected. English, Turkish,
  German, Polish and Chinese are complete; a text a community language does
  not have yet shows in English.
- **Domain availability** is checked through the registrar assigned to each
  domain extension, with the default registrar's bulk check kept for the
  rest. Thank you, [@terbora-core](https://github.com/terbora-core).
- **The client page** shows the client's information and billing identity in
  one panel. Thank you, [@hedon77](https://github.com/hedon77).

### Fixed

- **Invoices:** the "All" tab and the "All invoices" menu entry list paid and
  unpaid invoices; the list still opens on Unpaid. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Stripe:** the pay button names the currency ("Pay €12.00 by card"); the
  amount sent to Stripe is unchanged. Thank you,
  [@ertugrulkeyvan](https://github.com/ertugrulkeyvan).
- **Updates:** clicking **Update now** right after a check finished could be
  refused with "the updater is busy" - the page said "ready" while the
  updater was still cleaning up. The page now says so only once it is done.

### For developers

- Every language file is checked before it ships: it loads, keeps every
  placeholder the English text declares, and carries exactly the English
  markup. The community languages are reported, not enforced, so adding an
  English text no longer requires writing it in 25 languages.
  [Translations](docs/developer/translations.md) explains what is checked,
  texts that stay the same as English and how a language becomes complete;
  translators are credited in the README.

### Database changes

- `whmcs_import_profiles.product_mapping` (JSON, nullable) and
  `services.whmcs_product_name` (string, nullable): new columns.
- `2026_10_09_000001_drop_translation_rows_now_shipped_in_files`: the texts
  above used to be delivered as rows of `dynamic_translations`; they now ship
  in the language files, and a row that says exactly what the file says is
  removed (it would hide later corrections to the file). A text you changed
  yourself is different from the file and stays. What the pages show does
  not change.

### For theme and module authors

- New hook point `SitemapUrls`: return addresses (strings, or
  `['loc' => ..., 'lastmod' => ...]`) to add your public pages to the sitemap.
- Client layouts should print `ClientAreaHeadOutput` and
  `ClientAreaFooterOutput` (the tracking codes and the consent bar use them);
  the flavor theme now does.
- New view partials: `partials/seo-meta`, `partials/locale-alternates`,
  `partials/consent-bar`, and the `sitemap` view.

### Views a theme may override that changed

- `resources/views/admin/clients/show.blade.php`,
  `admin/config/currencies.blade.php`, `admin/config/languages/index.blade.php`,
  `admin/invoices/index.blade.php`, `admin/layouts/app.blade.php`,
  `admin/settings/general.blade.php`, `admin/whmcs-import/mapper.blade.php`.
- `resources/views/client/announcements/show.blade.php`,
  `client/auth/forgot-password.blade.php`, `client/auth/invite.blade.php`,
  `client/auth/login.blade.php`, `client/auth/register.blade.php`,
  `client/auth/reset-password.blade.php`, `client/auth/two-factor.blade.php`,
  `client/cart/configure.blade.php`, `client/kb/show.blade.php`,
  `client/layouts/app.blade.php`,
  `client/layouts/partials/language-selector.blade.php`,
  `client/unsubscribe.blade.php`.
- `resources/views/legal/layout.blade.php`, `sections/topbar.blade.php`,
  `welcome.blade.php`; `themes/flavor/views/client/layouts/app.blade.php`,
  `themes/flavor/views/welcome.blade.php`.

## 1.5.0-beta.1 — 2026-10-07

A beta: offered only to installations on the **beta** channel (**Setup →
Updates → Update channel**). After seven days without a regression the same
commit becomes 1.5.0 for everyone.

### Changed

- **The WHMCS import screens are redesigned.** A header that says what the
  importer promises (read only, preview before importing, every record
  logged) and the three steps; the connection form in groups and saved
  connections as cards; the import type as tabs; a count of the fields mapped;
  the preview, run and save buttons in a bar that stays in reach; the preview
  side by side; the log as coloured totals. Right to left and on phones, in
  every language.

### For developers

- The beta channel is covered end to end: tests for which channel offers
  which release, and an update lab scenario in which the stable channel does
  not see a beta, the beta channel updates to it, and then to the stable
  release made from the same commit.

### Database changes

- None.

### For theme and module authors

- Nothing changed for modules, themes or hooks.

### Views a theme may override that changed

- `resources/views/admin/whmcs-import/index.blade.php`,
  `mapper.blade.php` and `log.blade.php`; new: `_styles.blade.php` and
  `_steps.blade.php` in the same folder.

## 1.4.0 — 2026-10-07

### Added

- **Import from WHMCS** (**Setup → Import WHMCS**, for staff with the
  `manage_settings` permission). Connect to an existing WHMCS database - it is
  only read, nothing in it is ever changed - and bring clients (with their
  custom fields), domains and services over through a field mapper: a preview
  of every record, fixed values, regex transforms, saved mappings, three modes
  (add new, add and update, update only) and a log of every record added,
  updated, skipped or rejected, with the reason.
  - Imported clients get a login. Nothing is mailed during an import: the
    customer chooses a password with "Forgot password" when they arrive, so the
    import can run before the move is announced.
  - An update never moves a domain or a service to another client, and never
    changes the product and server a live service runs on.
  - In every shipped language.

  **Thank you, [@hedon77](https://github.com/hedon77)**, for starting the
  importer and building it - and for everything else you keep contributing to
  PNLCS.

### Fixed

- **Updates in a hosting account.** Under a hosting account's cron (Panelica,
  cPanel and others) the system temporary directory is often not writable, and
  the check of a git installation stopped with "Unable to create temporary
  file". The updater no longer needs it.
- **A git installation's first update** no longer plans to remove `tests/`,
  `docs/`, `tools/` and the other paths a release package leaves out; they
  stay where they are.

### Updating from 1.3.0

- **Setup → Updates**, or `php artisan pnlcs:update`.
- Running PNLCS 1.3.0 inside a hosting account, and the check stops with
  "Unable to create temporary file"? Run this one update with a temporary
  directory of your own; 1.4.0 needs nothing of the kind afterwards:

  ```bash
  mkdir -p ~/tmp && TMPDIR=~/tmp php artisan pnlcs:update
  ```

- Docker: image `panelica/pnlcs-runtime:1.5` (`docker exec pnlcs /usr/local/bin/update.sh`).

### Database changes

- Three new tables: `whmcs_import_connections` (the WHMCS database password is
  encrypted with `APP_KEY`), `whmcs_import_profiles` and `whmcs_import_logs`.
  No existing table or row is changed.

### For theme and module authors

- Nothing changed for modules, themes or hooks.

### Views a theme may override that changed

- `resources/views/admin/layouts/app.blade.php` (the Import WHMCS menu entry).

## 1.3.0 — 2026-10-07

The first release since **1.2.0** (2026-07-10). Everything in this file from
here down to 1.2.0 ships in it: the dated sections below give the detail of
each piece of work; this entry is the whole picture.

### Upgrading from 1.2.0

- **Update now if you run 1.2.0 with the API switched on.** In 1.2.0 an API
  request that carried a valid identifier but no secret was accepted. This was
  fixed on 2026-07-11, and 1.3.0 is the first release with the fix.
- 1.2.0 has no updater, so this one update is made by hand, once: follow
  [Updating by hand](docs/install/updating.md#updating-by-hand-before-13)
  and check out `v1.3.0`. From 1.3.0 on, **Setup → Updates** (or
  `php artisan pnlcs:update`) does it, keeping your changes.
- Every one of the 138 new migrations adds; none edits or deletes an earlier
  one. The few that change existing data are listed under *Database changes*.
- Take a backup first ([Backups](docs/install/backups.md)).

### What is new since 1.2.0

**Updates and releases**
- Signed releases on a **stable** and a **beta** channel; installations are
  updated only from releases. The rules are in [RELEASING.md](RELEASING.md).
- **Setup → Updates** and `php artisan pnlcs:update`: an update checks the
  release's signature and compares it with your installation before it changes
  anything. Your themes, modules, hook files, `.env`, uploads and data are never
  touched; your edits to PNLCS's own files are merged or kept; a clash is shown
  to you, file by file, and edited right on the page or uploaded. The site is
  in maintenance for the seconds it takes, the database is snapshotted first,
  and any failure puts every file and the database back.
- **It heals itself.** An update cut off by a crash, a restart or a killed
  process is rolled back by the scheduler within a minute, with no one acting.
- A progress card shows each step as it happens; a bar at the bottom of the
  admin pages says when a release is available (hide it, or turn it off).

**Dialogs**
- One dialog system for the whole panel: every confirmation and notice is a
  styled, translated dialog. No browser `alert()` or `confirm()` is left.

**Security** (detail in *2026-07* and *2026-09-23* below)
- The API authentication bypass of 1.2.0 is closed; API secrets are stored as
  hashes and compared in constant time; credentials can be limited to IP
  addresses; gateway and registrar secrets and EPP codes are encrypted at rest.
- Broken access control on admin routes, an SSL client-area IDOR and payment
  forgery on Stripe and Razorpay are fixed; login throttling is per account.
- An audit of every API endpoint and of the MCP server: secrets no longer leave
  the API, every action answers to the right permission.
- Optional reCAPTCHA on sign-up, sign-in, password reset, the contact form and
  the ticket form; sign-in history and an optional mail on a new device;
  staff 2FA recovery codes work and the backup codes are shown once.

**Billing and payments**
- A redesigned tax model (VAT by country and the buyer's tax identity), a
  second billing currency, and customers choosing the currency prices and
  invoices are shown in.
- Collecting due invoices with a stored card (Stripe, iyzico, PayPal), safe to
  run twice; staff charge a stored card for one invoice on demand.
- The Stripe pay form is the Payment Element, with Apple Pay and Google Pay,
  in the customer's language.
- New gateways: **Tpay** and **iyzico**; proforma invoices; KSeF (Poland) and
  late fees; customer-group discounts, promotion rules, product requirements on
  codes, stock control and product addons that can be sold.
- Customers pay several invoices in one go, pay from their balance, renew early
  and change a service's billing cycle or options; staff add and remove credit.
- Domain renewal invoicing with the registrar's renewal call, prorated
  upgrades and downgrades, and many fixes to invoices, refunds, commissions,
  reports and reminders from the July audit.

**Domains**
- Customers manage nameservers (including glue records), WHOIS privacy and the
  WHOIS contact, restore a domain from redemption, renew several on one
  invoice, and give a domain to another client account; staff move domains
  between accounts and edit privacy, contact and glue on the admin page.
- A domain ordered with hosting is checked, priced and registered; a free
  domain with hosting; "set up on my hosting" from a domain's page.
- The **Openprovider** registrar module; DomainNameAPI fixes (bulk search,
  renewals, nameservers, privacy read-back, dialling codes); WHOIS for
  second-level names and `.tr`; events and hooks for registration, renewal,
  transfer and expiry; a registrar balance on the dashboard.

**Hosting with Panelica**
- Self-service tools in the client area: email, files (upload, drag and drop),
  databases, FTP, subdomains, cron jobs, DNS zone editing and backups, with a
  live dashboard of the account's usage.
- Managed resource plans, live usage graphs and one-click sign-in to the panel;
  **Live Servers** for staff.
- An **app catalogue** sold as one product, any app: customers pick and run
  containerised apps, served on their own domain, with a shell from the card.

**Proxmox VE**
- Selling VPS on Proxmox end to end: one VPS panel for customer and staff,
  order options, an image library and a step-by-step guide; customers give SSH
  keys when ordering or reinstalling.

**Store and client area**
- Guests shop and open the account at the payment step; the invoicing address
  is asked where the account is opened; email address confirmation (existing
  accounts are treated as confirmed).
- Sign in with **Google** and **GitHub**; the account owner invites and manages
  the account's users; contacts receive the emails they were added for.
- Marketing email consent with proof; personal data exported as one JSON file;
  the client area works on phones; country-aware billing identity fields.
- Order questions (a product's own custom fields), downloads limited to owners
  of particular products, private files with a download record, and a
  product's files on its service page.

**Tickets**
- Customers close and rate tickets; staff open tickets for customers, change
  status, priority, department and assignee from the ticket page, keep internal
  notes, use predefined replies, delete tickets, and inactive tickets close by
  themselves.

**Admin**
- Staff place an order for a customer; accept or cancel several orders at once;
  edit a service's record; to-do tasks for staff; mass mail recipients picked by
  product, server, status, group or domain.
- Search for invoices, services, domains, tickets, orders, menu pages and
  settings from the admin bar; how long each log is kept, set from the panel.
- **Setup → Modules** with an on/off switch for every module; fraud screening
  (MaxMind minFraud, FraudLabs Pro); phone verification through Twilio Verify
  or any SMS provider an addon installs; Telegram as a notification channel;
  configurable suspension grace and opt-in auto-termination.

**Extensibility**
- Addons bring their own service provider, menu entries, settings and
  `upgrade()`; modules are found by their manifest; new hooks (output hooks for
  the head, footer and service page; `EmailPreSend`, `InvoiceCancelled`,
  `ClientEdit`, `ClientDelete`, `ShoppingCartValidateCheckout`, `DailyCronJob`,
  `DownloadRequested`, `ServiceUnsuspended`, domain lifecycle hooks); a
  callback route for gateways without one of their own.

**API and MCP**
- All 171 API actions work and are documented; client SSO, invitations and
  per-login permissions; one error shape. `pnlcs-mcp`, a Model Context
  Protocol server, checked against the API reference.

**Languages and documentation**
- Complete German, Polish and Simplified Chinese; a full Turkish review; a
  language can be translated with AI from the panel.
- A full documentation site (installation, guides, developer, API, MCP,
  troubleshooting, FAQ) and a knowledge base that ships with the product.

### Database changes

All 138 migrations add tables, columns or rows. These also change existing data:

- `hash_api_credential_secrets`: API secrets are stored as SHA-256 digests.
  Clients keep sending their secret; it cannot be read back from the database.
- `encrypt_gateway_registrar_secrets`, `encrypt_epp_code_on_domains`: these
  values are encrypted with `APP_KEY`. Keep your `.env`.
- `rebuild_tax_rules`: `tax_rules.level` is replaced by `is_default`; the old
  catch-all rule becomes the default, so tax keeps applying.
- `extend_docker_apps_for_selling`: `docker_app_logos` is renamed
  `docker_apps`.
- `treat_existing_accounts_as_verified`: accounts that existed before email
  confirmation are marked confirmed, so no customer is locked out.
- `email_templates_multilingual`, `change_phone_prefix_length_to_4`,
  `add_google_login_to_users`: columns are widened or made nullable.

### For theme and module authors

- Modules and themes can state the PNLCS versions they work with
  (`"requires": {"pnlcs": ">=1.3 <2"}`); an update outside the range waits.
- New built-in themes, modules and hook files take the `pnlcs-` prefix.
- New hooks and addon capabilities: see *Extensibility* above and
  [Hooks](docs/developer/hooks.md).
- Confirmations use `pnConfirm(event, message)` / `pnDialog`; never the
  browser's `confirm()` (a test fails on it).

### Views a theme may override that changed

264 files under `resources/views` changed since 1.2.0. If your theme replaces
any of them, compare your copy: the updater lists, for your installation,
exactly the ones your active theme overrides.

### Updates in detail

#### Added

- **Releases on two channels.** PNLCS now ships as signed releases: stable, and
  beta about a week earlier. Installations are updated only from releases,
  never from the code under development. The rules every release follows are
  in [RELEASING.md](RELEASING.md).
- **Setup → Updates**, and `php artisan pnlcs:update`. An update downloads the
  release, checks its signature, and compares it with the installation before
  it changes anything:
  - your own themes, modules, hook files, `.env`, uploads and data are never
    touched;
  - your changes to PNLCS's own files are merged with the new version, or
    kept when the new version leaves the file alone;
  - when a change of yours and the new version clash, the update does not
    start: you choose, per file, the new version (yours is kept aside), yours,
    or a file you merged by hand;
  - the site is in maintenance for the few seconds the update takes; the
    database is snapshotted first, and if a migration, the new code or the
    health check after it fails, every file and the database are put back
    and the site comes back on its previous version;
  - an update cut off by a crash is rolled back with
    `php artisan pnlcs:update-rollback` (in Docker, by the container's next
    start), and nothing else runs until it is.
- A daily check tells administrators when a release is available
  (`update.available` in **Setup → Notification Channels**), and the results
  of updates are notified too (`update.completed`, `update.failed`).
- Modules and themes can state the PNLCS versions they work with
  (`"requires": {"pnlcs": ">=1.3 <2"}`); an update outside the range waits.
- A new permission, `manage_updates`, held by full administrators.

#### Docker image 1.5 (published on Docker Hub separately)

- The first start installs the newest signed release instead of cloning the
  development branch; dependencies and assets come built.
- `update.sh` and `AUTO_UPDATE=1` use the updater. Earlier images reset the
  code to the development branch and discarded changes made inside the
  container; recreate the container on 1.5 before updating.
- A code volume that holds an installation is never wiped, with or without a
  `.git` folder; an update cut off by a restart is rolled back on start.

#### For theme and module authors

- New built-in themes, modules and hook files take the `pnlcs-` prefix, so they
  never land on a name you use.

## 2026-09-25 — A domain ordered with hosting is checked, priced and registered

Reported in GitHub issue #48.

### Fixed

- **"Register a new domain" on a hosting order did nothing but leave a note.**
  The name was never checked, never priced, never put on the invoice and never
  sent to the registrar: the customer paid for the hosting alone and believed
  the domain came with it. The same was true of "Transfer". The domain now goes
  into the cart as a line of its own, at the price on the domain price list,
  and is registered (or transferred) when the invoice is paid, exactly like a
  domain bought from the domain search.
- The name is checked before anything goes into the cart: a registered name
  cannot be ordered as a new registration, a name the registry could not
  answer for is not assumed to be free, a name nobody has registered cannot be
  transferred, a transfer asks for the EPP code, and an extension the shop does
  not sell is refused without leaving the hosting in the cart on its own.
- The order summary on the configure page shows whether the name is available
  and what it costs, and adds it to the total.
- The cart names a domain line "Domain registration" or "Domain transfer" with
  its term, instead of "Product" and a dash.

## 2026-09-25 — The client area on phones

Reported in GitHub discussion #3, and measured in a browser at 320, 360, 375,
768, 1024 and 1280 pixels on every client page before and after.

### Fixed

- **On a phone the menu button was off the screen.** The language name, the
  user's name and the login and sign-up buttons pushed it past the right edge,
  so a visitor could not open the menu at all. On narrow screens these now
  shrink to icons or move into the menu, and a long company name is shortened.
- **A store with many product groups broke the desktop bar.** Every group was
  its own bar item; with a dozen groups the bar was 2,400 pixels wide on a
  1280-pixel screen. The groups are listed in the Services menu now, and a bar
  that still does not fit folds into the menu button.
- **Lists scrolled the whole page sideways** (services, domains, invoices,
  quotes, tickets, contacts, affiliates). A wide table now scrolls inside its
  own card.
- The contact, change password and new ticket pages keep their side column
  beside the form only when there is room for it; the knowledge base, the
  payment notification form, the order summary and several button rows no
  longer overflow narrow screens; the top bar of the home page and the guide
  pages' side menu fit a phone.

## 2026-09-24 — API permissions, MCP server checked against the API

### Fixed

- **Two API actions answered to the wrong permission.** `resetpassword` (a
  customer login's password) was allowed with "manage settings" instead of
  "edit clients", and `createorupdatetld` (domain prices) with "manage domains"
  instead of "manage servers", the permission the admin area asks for the same
  change. Each has a test that fails on the old mapping.
- Four API methods that no route reached were removed.
- The order statuses in the API reference are written as PNLCS stores them:
  `pending`, `active`, `cancelled`, `fraud`.

### Changed

- **Signing in to the hosting panel opens it in a new tab** from the service
  page and the containers tab, as it already did from the backups tab, so the
  client area stays open. From ENA Hosting.

### MCP server 1.0.7

- **Every tool is now checked against the API reference.** A new test reads
  `docs/api/openapi.json` and fails when a tool calls an action that does not
  exist, uses the wrong HTTP method, sends a parameter the action does not
  take, or leaves out one the action requires.
- `list_tickets` can filter by client, and lists the ticket statuses as
  PNLCS writes them.
- `list_invoices` names all nine invoice statuses; four were missing.

## 2026-09-24 — The complete documentation, staff 2FA recovery codes

### Documentation

The [documentation](https://docs.pnlcs.com) now covers PNLCS end to end:

- **Installation**: requirements, Docker, your own server (Ubuntu, Debian,
  AlmaLinux; every command tested on fresh servers), a hosting-panel account,
  updating, backups and a security checklist.
- **Guides** for the Modules screen, Live Servers, languages and translations,
  and client logins and permissions, alongside the updated existing ones.
- **Developer**: writing a module, hooks (five that were missing are listed
  now), themes, translations, contributing.
- **Troubleshooting** and an **FAQ**; every scheduled command, with its
  schedule.

Going through the product page by page corrected what the old pages said:
menu paths that no longer exist, a tax setting (prices with tax included) and
a per-product tax switch that PNLCS does not have, a two-factor requirement
per staff role that does not exist, staff being emailed their login (they are
not), the number of themes (16), and the queue worker advice.

### Fixed

- **Staff two-factor recovery codes did not work.** Turning 2FA on showed eight
  codes and stored none: the admins table had no column for them, so a member
  of staff who kept the codes and lost the phone was locked out. They are
  stored now, encrypted, and each works once.

## 2026-09-24 — Domain fixes from ENA Hosting, "set up on my hosting"

Found by **ENA Hosting** running PNLCS in production, fixed on their own
install and taken into PNLCS so every install has them. Thank you!

### Fixed

- **A paid domain could be marked active without being registered.** The
  DomainNameAPI registrar module shipped without being registered, so it could
  not be configured, and a domain naming a registrar that cannot be loaded was
  treated as having no registrar and marked active. Such a domain now stays
  pending and the operator is notified; a domain with no registrar at all
  (bought elsewhere, billed here) is still recorded as active.
- The daily domain sync warns (at most weekly) about an active domain its
  registrar does not know. DomainNameAPI now passes its own "not found" words
  through, so the warning can recognise them.
- **Customers could not change their nameservers**: the client area showed
  them read-only, though the route to change them existed. The domain page
  has the form now.
- **DomainNameAPI refused every nameserver change**: it sent POST where the
  API takes PUT, and read the empty success answer as a failure.
- **A seller in Turkey could not take an order**: checkout required a phone
  number and never asked for it. The billing address fields ask for it now.
- Turkish, German and Polish error messages name form fields in their own
  language instead of English.
- The registrar balance watch (DomainNameAPI by default) no longer warns an
  install that has not configured that registrar.

### New

- **Set up on my hosting**: from a domain's page, a customer adds the domain
  to one of their hosting accounts and points its nameservers there in one
  step (they choose the account when they have several). Nameservers come from
  the server the account is on, else the registrar's defaults. Works with any
  server module that implements `HostsAccountDomains`; Panelica does.

## 2026-09-24 — Complete API reference, MCP guide, API error shape

### Documentation

- **Every API action is documented**: all 171, with parameters (and which are
  required), response fields, errors, the permission it needs and a curl
  example that works as written. Plus an OpenAPI 3.1 file to import into
  Postman, Insomnia or Bruno. See the API section of the
  [documentation](https://docs.pnlcs.com/api/).
- The pages are generated from the route table and `config/api_docs.php`
  (`php artisan pnlcs:api-docs`); a test fails when a route has no entry, when
  a parameter documented as optional turns out to be required (or the
  reverse), when an example does not reach its endpoint, or when the pages on
  disk are stale.
- **MCP server guide** and a tool reference generated from the server's own
  tool list.
- The admin **API Documentation** screen described a single `/api/v1` address
  taking an `action` parameter (it answered 404), listed a GET-only action as
  POST (405), sent invoice lines in a shape the API ignored, named the
  `validatelogin` password parameter wrongly and left out required
  parameters of several actions. It now shows what really works, in all five
  languages, and links to the full reference. Twelve action descriptions that
  did not match the code were corrected, and 91 missing ones were added.

### Security

- `/api/v1/gethealthstatus` answered **without a credential**, giving anyone
  the PHP and framework versions, disk and memory figures, and the database
  error when the database was down. It needs a credential now; the public
  uptime probe is `/api/health`, which says only up or down.

### API

- **Every error now has `result: error`.** Validation failures (422), an
  unknown action (404), the wrong method (405, which now names the right one)
  and the rate limit (429, with `Retry-After`) came back in the framework's own
  shape, without the `result` field that WHMCS-compatible clients test. The
  validation `errors` list is kept alongside.
- **Credentials can be restricted to IP addresses** from the API Credentials
  screen (and with `allowed_ips` in `createoauthcredential` /
  `updateoauthcredential`). The API always enforced such a list, but nothing
  could set one. The screen can also edit a credential and switch it off
  without deleting it.

### MCP server 1.0.6

- `list_clients` said it listed the newest clients first; the API lists the
  oldest first. The description is corrected and `orderby` / `sorting` were
  added, so "newest first" can be asked for.

## 2026-09-23 — API & MCP security audit, German, modules, Live Servers

### ⚠️ Action required if you used pnlcs-mcp 1.0.4 or older

**Rotate the API credential you gave it.** Versions up to 1.0.4 sent the
identifier and secret in the query string of every read, so they were written
to your web server's access log, to any proxy in between and to request logs.
Create a new credential under **Setup → API Credentials**, put it in your MCP
client's configuration, update to `pnlcs-mcp` 1.0.5 (which sends credentials
only in the `X-API-Key` / `X-API-Secret` headers), and delete the old
credential.

### Security

- **Secrets no longer leave the API.** SSL certificate private keys
  (`getsslorders`, `getsslorder`), domain transfer (EPP) codes
  (`getclientsdomains`), the support mailbox password (`getsupportdepartments`,
  `gettickets`, `getticket`) and contact password hashes
  (`getclientsdetails`, `getcontacts`) were part of the responses. They are
  hidden at the model now, so no endpoint can return them.
- A **disabled** staff account's API credential and password stopped working
  only in the admin area; the API refuses them now.
- An account with **two-factor authentication** could reach the API with its
  password alone; it needs an API credential now.
- `createoauthcredential` created keys owned by the first administrator and
  needed only "manage settings"; keys now belong to the caller and need
  "manage staff", as on the staff screen.
- Projects, quotes, affiliates, products, promotions, registrars, module
  settings and mail endpoints answer to the same permissions as their screens.
- Reflected XSS on the client **reset-password** page (the token and email
  from the URL were printed unescaped) is fixed.
- The SSL provider password was printed into the SSL settings page and stored
  in plain text; it is never rendered now and is stored encrypted.

### API correctness

- `getclientsproducts`, `getclientsdomains` and `gettransactions` ignored
  `clientid` and returned **every customer's** records; they filter now.
- `deleteuserclient` deleted the login instead of removing it from one
  account; `geninvoices` ignored `clientid` and billed everyone (filters are
  refused now); `blockticketsender` blocked signups instead of tickets.
- Replies, notes, log entries and project messages are signed by the caller,
  not by whatever the request said.
- The parameter names the API reference documents (the WHMCS names) are the
  ones the API reads; the reference was corrected where it was wrong.
- Newly implemented: `sendemail`, `sendadminemail`, `resetpassword`,
  `activatemodule`, `deactivatemodule`, `getmoduleconfigurationparameters`,
  `updatemoduleconfiguration`, `triggernotificationevent` (new `api.custom`
  notification event), `starttasktimer`, `endtasktimer`, `addproduct`,
  `updatepaymethod`, `deletepaymethod`, `modulecustom`, `createssotoken`
  (one-time client-area sign-in links), `createclientinvite` (account
  invitations) and `getuserpermissions` / `updateuserpermissions`
  (per-login permissions, enforced in the client area; owners and existing
  logins keep full access).
- Still answering 501 on purpose: `addpaymethod` (cards are added by the
  customer at the gateway's form; card numbers never pass through PNLCS),
  `capturepayment`, `domainupdatewhoisinfo`, `domainrelease`,
  `encryptpassword`, `decryptpassword`.

### pnlcs-mcp 1.0.5

Credentials in headers only; client-scoped tools also send `userid` so older
installs filter too; ticket replies are filed as staff; the live test checks
the data, not only "success".

### German

A complete German translation, **contributed by Dirk Mehmke** — thank you!
Reviewed and merged with a handful of corrections.

### Admin

- **Setup → Modules**: every installed module with an on/off switch.
- Third-party modules are discovered from a `pnlcs.json` manifest
  (PR #47, thanks to @terbora-core); see "Writing your own module" in the
  README.
- **Live Servers** quick action: one-click sign-in to your Panelica servers.
- Fully translated languages can be chosen as the default language.

## 2026-09 — Tax model, extensible addons, Tpay & Polish-market billing

A round of billing and extensibility work, largely from community
contributions (thanks to [@hedon77](https://github.com/hedon77)), merged after
review. The features below are live; the wider Polish-localization series
(company lookup, KSeF e-invoicing, proforma flow) is still in review.

### Billing & tax

- **Redesigned tax model** (#14, `9cc5999`). VAT is matched by country and
  state with exactly one rate marked as the default — an exact country+state
  match wins, then the country default, then the global default. Invoice items
  carry their own VAT rate and label (per-line VAT), and a new invoicing
  **product catalog** (goods/services with a unit and rate) can seed invoice
  lines. The long-broken secondary tax (`tax2`), which was configurable but
  never actually charged, is removed; multi-rate jurisdictions use per-line
  rates instead. The migration promotes any existing catch-all rule to the
  default so taxation keeps applying after upgrade.

### Payments

- **Tpay (Poland) payment gateway** (#13, `f02f450`). Redirect-based Tpay Open
  API integration (BLIK, quick transfers, cards) with OAuth2 tokens, refunds,
  and webhook verification that requires both the JWS signature (RFC 7515, x5u
  certificate validated against the Tpay CA) and the md5 checksum.

### Extensibility

- **Generic addon settings framework** (#22, `3a06717`). Addons declare their
  own config fields and persist them in a per-addon settings store that is
  encrypted at rest, the same treatment gateway and registrar secrets get, and
  is managed from an addon settings screen.

### Security

- **Deleting a client removes its orphaned login accounts** (#16, `5c705ba`).
  A soft-deleted client previously left its `User` login able to sign in;
  logins that belong only to the deleted client are now removed, while accounts
  shared with another client are only detached.

### Admin experience

- **Formatted invoice number** shown in the admin invoice list (#24,
  `9be9e61`).

## 2026-07 — Security hardening, billing completeness & full Panelica integration

A large body of work focused on making PNLCS an enterprise-grade, self-hosted
WHMCS alternative: closing security gaps, completing the billing lifecycle,
achieving full parity with the Panelica control panel, and polishing the admin
and customer experience. Every change ships with automated tests; the suite is
green (769 passing).

### Security

- **API authentication bypass fixed** (`dae945a`). The API key branch only
  validated the secret when one was present, so a request with a valid
  identifier but no secret was authenticated. The secret is now mandatory and
  compared in constant time (`hash_equals`).
- **API secrets stored as SHA-256 hashes** (`0f805d1`, `d5f4ce9`). Credentials
  are no longer kept in plaintext; authentication hashes the presented secret
  and compares/looks up by digest. A migration hashes existing rows, so current
  clients keep working with their plaintext secret.
- **Per-credential API IP allowlist** (`55ccb52`). `ApiCredential.allowed_ips`
  is now enforced (plain IPs or CIDR, IPv4/IPv6); an empty list means no
  restriction.
- **Gateway & registrar secrets encrypted at rest** (`58c53f9`). Stripe/PayPal/
  Razorpay/Authorize.Net keys and registrar credentials are encrypted via a
  graceful cast that still reads legacy plaintext during the transition.
- **Password reset hardened** (`8d80074`). The reset token was written to the
  application log and no email was sent; it is now delivered by email and never
  logged. No user enumeration.
- **Admin broken access control fixed** (`d32bcab`). A block of state-changing
  admin routes (affiliate payouts, quote conversion, billable items, client
  groups, projects, system diagnostics) sat outside any permission group and is
  now guarded. The test harness's admin factory was corrected to a full-admin
  default, clearing ~150 permission-related test failures.
- **SSL client-area IDOR fixed** (`4a9c7a8`). The SSL controller authorised by
  user id instead of client id, exposing another client's SSL orders and
  private keys; now scoped by client id.
- **Payment forgery closed for Stripe and Razorpay** (`f083090`). Both confirm
  endpoints trusted browser-supplied ids; they now verify with the gateway and
  credit only the gateway-reported amount (PayPal was already fixed).
- **Login throttling tightened** (`dd598b6`). Per-account (email/username + IP)
  lockout after 5 failed attempts, plus a stricter coarse route limit.

### Billing

- **Domain renewal invoicing** (`1b9824b`). Registered domains are now billed on
  renewal; a payment advances the service by one cycle and the domain by its
  registration period (fixing a latent re-invoice bug).
- **Prorated upgrades / downgrades** (`1b9824b`). Product changes are prorated
  for the days left in the cycle; upgrades raise an invoice and apply the
  package change on payment, downgrades apply immediately.
- **Registrar renewal API call** (`277aabd`). Domain renewal now performs the
  real registrar `renew()` call, with a local date-advance fallback; fixes a
  Carbon date double-advance bug.
- **Staff role permission codes corrected** (`8817b5e`). Seeded example roles
  used non-canonical permission strings that 403'd real staff.

### Panelica control-panel integration (full parity)

- **Managed resource plans** (`21e4f5d`). A product can define its own resource
  limits and PanelicaModule builds/syncs a matching panel plan on provisioning,
  mirroring the Panelica WHMCS module exactly: CPU %, RAM, inode, IOPS, disk
  I/O, network, processes, disk, bandwidth, websites, subdomains, email,
  databases, FTP, cron, containers, SSH level, quota mode, ModSecurity, PHP
  limits, backups.
- **Resource limits UI on the product editor** (`878f978`). Set the full managed
  limit set from the product page, or reference an existing panel plan.
- **Panel plan dropdown** (`611931a`). The product editor loads the panel's
  plans into a dropdown, falling back to a text field when the panel is
  unreachable.
- **One-click control-panel SSO** (`c1b8c0e`). The service page offers a
  "Login to Control Panel" button that mints a one-time SSO url and redirects
  the customer into their panel; scoped by client id.
- **Live resource usage graphs** (`611931a`). The service page shows live disk,
  bandwidth and account counts pulled from the panel via a scoped usage
  endpoint; also fixes the usage-polling cron, which read non-existent keys and
  never populated disk limits.

### Admin & customer experience

- **Dashboard quick actions** (`3acb172`). Permission-gated shortcuts to create
  a product, add a server, add a client and create an invoice.
- **README**: prominent live-demo link (hosting.panelica.com) and an updated
  module compatibility table.

### Distribution

- **Docker runtime `panelica/pnlcs-runtime:1.4`** rebuilt on a fresh
  `php:8.4-fpm-alpine` base and published; the Panelica app template points at
  it. Application code is cloned from GitHub at runtime, so code updates reach
  installs via a fresh deploy or `docker exec <slug> /usr/local/bin/update.sh`.
