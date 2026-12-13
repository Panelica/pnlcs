# Security checklist

Go through this list after installing, and again whenever you change the
server.

## The server

- [ ] **HTTPS everywhere.** `APP_URL` starts with `https://`, and HTTP
  redirects to HTTPS ([installation step 15](native.md#15-turn-on-https)).
  Checkout and the admin login must never run over plain HTTP.
- [ ] **The web root is `public/`**, never the project directory.
  `curl -sI https://example.com/.env` must answer 403 or 404.
- [ ] **`APP_DEBUG=false`** in `.env`. With debug on, an error page shows
  stack traces and configuration to anyone.
- [ ] **`.env` belongs to the web server user, mode `640`.** It holds the
  database password and `APP_KEY`.
- [ ] **The install wizard is closed.** `https://example.com/install` answers
  404 once the wizard has finished.
- [ ] **Backups leave the server** ([Backups](backups.md)), and `.env` is part
  of them: without its `APP_KEY` the stored gateway and registrar keys cannot
  be read back.
- [ ] **You update regularly** ([Updating](updating.md)).

## Staff accounts

- [ ] **Two-factor authentication** on every staff account: each person turns
  it on under **My Account** (the menu under their name).
- [ ] **Least privilege.** Every role grants only what its people need
  ([Staff & Roles](../guides/staff-and-roles.md)); keep full-administrator
  roles for the few who need them.
- [ ] **Delete accounts when people leave** (**Setup → Admin Accounts**). The
  person can no longer sign in, and the account's API credentials stop working
  at once.
- [ ] **Read the activity log** now and then: **Utilities → Activity Log**
  records who did what.

## API credentials

- [ ] One credential per integration, owned by a staff account with only the
  permissions that integration needs.
- [ ] **Restricted to the addresses it is used from**: **Setup → API
  Credentials → Edit → Allowed IP addresses**.
- [ ] Credentials are sent in the `X-API-Key` / `X-API-Secret` headers, never in
  URLs ([API overview](../api/index.md#authentication)).

## Customers and orders

- [ ] **Email verification for sign-ups** is on (**Setup → General Settings →
  Email Verification**; on by default). Besides stopping the order and the
  ticket form, it keeps bots from using your sign-up and reset forms to mail
  strangers: an unproven address gets the verification mail only, and the
  reset form mails it once a day at most.
- [ ] **Fraud screening** is set up if you sell to people you do not know:
  MaxMind or FraudLabs Pro under **Setup → General Settings → Fraud
  Screening**. Orders it holds wait in **Orders → Fraud**.
- [ ] Customers can protect their own logins with two-factor authentication
  from their **Security** page in the client area.
- [ ] Abusive addresses and domains go on **Setup → Banned IPs** and
  **Setup → Banned Emails**.
- [ ] If bots open accounts through Tor, switch on **Setup → General
  Settings → Security → Tor network**. Sign-up, password reset, the contact
  form, new tickets and a visitor's checkout then refuse Tor exits, with a
  message saying why; signing in, browsing and paying stay open. The list of
  exits is the Tor Project's (`check.torproject.org/torbulkexitlist`, IPv4
  only), fetched when the switch is saved and every hour after
  (`php artisan pnlcs:tor-exit-list` fetches it by hand). A download that is
  not the list keeps the previous one.
- [ ] To flag orders from Tor rather than refuse them, set **Fraud score for an
  order from the Tor network** in the same card (0, the default, is off). An
  order from a Tor exit then scores at least that much, never added to the
  other rules, so 60 or more holds it for review. It reads the same list.

## What PNLCS does on its own

These need no setting; they are here so you know what is already covered.

- **Browser-side headers** on every page: `X-Frame-Options: SAMEORIGIN` (no
  other site can frame the admin or client area under its own buttons),
  `X-Content-Type-Options: nosniff`, `Referrer-Policy:
  strict-origin-when-cross-origin`, and `Strict-Transport-Security` over
  HTTPS. A header your web server already sends is left as it is, so you can
  set a stricter one there.
- **Credential settings are encrypted at rest**, with `APP_KEY`: the mail
  password, the Google and GitHub client secrets, the reCAPTCHA secret and the
  OpenAI, Twilio, WhatsApp, FraudLabs, MaxMind and official-rate keys.
  Gateway, addon, registrar and server credentials already were. A copy of
  the database — a backup, a dump sent to support — no longer hands them
  over. The flip side is in the checklist above: a backup without `.env`
  cannot be read back.
- **Wrong second-factor codes are counted per account**, not only per visitor:
  five wrong codes and that account waits fifteen minutes, whatever address or
  session the next guess comes from.
- **Changing a password signs that login's other sessions out.** Somebody who
  was in the account is out of it as soon as its owner changes the password —
  which is the point of changing it.
- **The seeded administrator has no password anybody knows.** `php artisan
  db:seed` prints a random one once; set `PNLCS_ADMIN_PASSWORD` beforehand to
  choose it yourself. The install wizard replaces it with the account you
  choose either way.

## Reporting a vulnerability

Please do not open a public issue. Write to
[security@pnlcs.com](mailto:security@pnlcs.com); the
[security policy](https://github.com/Panelica/pnlcs/blob/main/SECURITY.md)
explains what happens next.
