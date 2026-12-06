# Client Logins & Permissions

A **client** is an account: the company or person you bill. A **login** is a
person who signs in to the client area. They are separate on purpose:

- one account can have **several logins**: an owner, an accountant, a
  developer;
- one login can open **several accounts**, and switches between them from the
  client area menu.

## The owner

The login that opened the account (by registering, or created with the
account) is its **owner**. The owner can do everything, always.

An account with no login at all (one brought in from another system) gets its
owner from the first invitation sent by staff that is accepted; see
[First logins for accounts without one](#first-logins-for-accounts-without-one).

## Changing the email address

A customer changes the address they sign in with on **My Profile**, confirmed
with their current password; the account's address changes with it.

When you change an account's email address on its edit page (or with the
API's [updateclient](../api/clients.md#updateclient)), the login that signed in
with the old address moves to the new one, so the customer signs in with the
address you entered. Either way:

- the new address is asked to confirm itself, as at sign-up;
- the old address is told that the sign-in address changed;
- a login on another address (an invited accountant, a login imported from
  WHMCS with its own address) keeps it;
- an address another login already signs in with is refused, and nothing is
  changed.

## Other logins and what they may do

Each other login on an account has a set of **permissions**. A login without a
permission cannot open that part of the client area; the page answers with a
message telling them to ask the account owner.

| Permission | Opens |
|---|---|
| `profile` | The account's profile and billing details |
| `contacts` | Contacts |
| `products` | Services: the list and their pages |
| `manageproducts` | Changing services: upgrades, cancellations, hosting management |
| `productsso` | Signing in to a service's control panel |
| `domains` | Domains: the list and their pages |
| `managedomains` | Changing domains: nameservers, lock, auto-renew, EPP code |
| `invoices` | Invoices, payment methods and account credit |
| `quotes` | Quotes |
| `tickets` | Support tickets |
| `affiliates` | The affiliate programme |
| `emails` | Email history |
| `orders` | Checking out new orders |

Logins created before permissions existed keep full access.

The permissions hold everywhere that part of the account is reached, not only
on its page: the client-area dashboard counts and lists only the accounts whose
services, domains, invoices and tickets this login may see, the account balance
appears with the invoices, and the gateway endpoints an invoice page calls to
take a payment ask for `invoices` as well — so a login invited for tickets
cannot pay with the account's stored card from somewhere else.

A login that is not the account holder saves its **own** name and address on
**My Profile**; the account keeps its name and the address its invoices go to.

## Inviting someone to an account

An invitation is an email with a link, valid for **7 days**. The person opens
it, creates a login (or signs in with the one they have) and joins the account
with the permissions chosen for them.

!!! note "Through the API for now"
    Inviting, and changing a login's permissions, have no screen in the admin
    or client area yet. Use the API:
    [createclientinvite](../api/clients.md#createclientinvite),
    [getuserpermissions](../api/clients.md#getuserpermissions) and
    [updateuserpermissions](../api/clients.md#updateuserpermissions).
    To take a login off an account: [deleteuserclient](../api/clients.md#deleteuserclient).

## First logins for accounts without one

Accounts brought in from another system often have no login: the customer has
never signed in to PNLCS. Two ways to give them one, both making the usual
invitation (valid for 7 days, replaced by a newer one for the same address):

- **One at a time, by hand.** On the client's page, under **Quick Actions**,
  enter an address and press **Invite link** (needs the `edit_clients`
  permission). The link is shown once and nothing is mailed: you send it to the
  customer yourself, for example before PNLCS sends any mail.
- **All at once, by email.** `php artisan pnlcs:send-client-invites
  --admin=<username>` mails the **Account Invitation** email template to every
  active account without a login, at its email or, when that is a placeholder
  (`.invalid`, `.test`, `.example`), its billing email. It is a dry run that
  only lists what it would do until you add `--send`. Accounts whose invitation
  is still open are skipped unless `--resend`; `--client=<id>` (repeatable)
  limits the run. The template can be reworded, or switched off, under the
  email templates.

The first of these invitations accepted makes that login the account's
**owner**. Later invitations to the same account make ordinary logins, as
before.

## Contacts are not logins

**Contacts** (the **Contacts** page in the client area; admin: the client's
contacts) are people you may email about the account, for example a billing
contact. They do not sign in.

## Signing a customer in for them

- From the admin area, staff with the permission can open the client area as
  the customer, to see what they see.
- Integrations can create a **one-time sign-in link** with
  [createssotoken](../api/clients.md#createssotoken): valid for 60 seconds and
  one use, to the client area page you choose.

## Protecting logins

Each login can turn on **two-factor authentication** from its **Security**
page in the client area, and sign out its other sessions there.
