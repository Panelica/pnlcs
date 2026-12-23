# Support Mail Piping

Let customers open and reply to tickets **by email** — they email your support
address and it becomes a ticket automatically, and their email replies land on
the right ticket.

## How it works

PNLCS checks a mailbox on a schedule (every 5 minutes). For each new message:

- A reply whose subject contains `[Ticket #123456]` is added to that ticket.
- A reply whose subject has lost that marker is added to the ticket whose email
  it answers, while that ticket is open.
- Anything else opens a **new ticket**.

Outgoing ticket emails already carry the `[Ticket #TID]` marker, so customer
replies thread correctly. The second rule reads the ticket number from the
Message-ID of the answered email. A mail service that puts its own Message-ID on
outgoing mail leaves only the subject to go by, so keep the marker when you
change a ticket email template; saving a subject without it shows a warning.

## Set it up

**Setup → Ticket Departments → (edit a department) → Mail Import**

Fill in the mailbox this department should read:

| Field | Example |
|-------|---------|
| Protocol | IMAP (recommended) or POP3 |
| Host | your mail provider's IMAP or POP3 server |
| Port | `993` (IMAP SSL) / `995` (POP3 SSL) |
| Encryption | SSL or STARTTLS |
| Username | the support mailbox, for example `support@example.com` |
| Password | the mailbox password |
| Folder | `INBOX` |

Options:

- **Delete after import** — remove messages from the mailbox once processed
  (recommended for POP3).
- **Accept unknown senders** — create tickets from people who don't yet have a
  client account (useful for presales). Off by default.
- **Keep only the new text of an emailed reply** — a reply sent from a mail
  program carries the earlier conversation under it; the import stores what the
  customer wrote and leaves the quote out. On by default.

Enable **mail import** for the department and save.

## Replies by email

While a department reads its mailbox, the ticket emails it sends to customers
start with the line *Please write your reply above this line.* A reply is cut
at that line. Where the line is missing (a rewritten email template, a mail
program that drops it) the reply is cut at the usual start of a quote: the
quoted block of an HTML mail, "Original Message", the From / Sent block Outlook
adds, or the lines starting with `>` at the end of the mail.

Signatures and company footers are not a quote and stay. A new ticket opened
by email is stored as it arrives; only replies are cut.

Nothing is lost when a cut is wrong: under the reply on the ticket page,
**Show original email** opens the mail as it arrived.

## Send from the department's address

Ticket emails are sent from the shop's own sender. To send a department's ticket
emails from the address its customers write to, tick **Send this department's
ticket email from this address** when you edit the department. It is off until
you do.

Check first that your mail server may send for that address: its domain needs
SPF and DKIM records that cover the server, and the SMTP account has to accept
the address as a sender. Otherwise the emails are refused or land in spam.
Bounces go to the department's address.

A sender entered on an email template (**Setup → Email Templates → Edit**)
replaces both.

## Safety built in

- **Auto-replies and bounces** (out-of-office, mailer-daemon, no-reply) are
  ignored, so you never get a ticket loop.
- The department's own address is skipped.
- A message that fails to process is left in the mailbox and retried next run.

## Requirements

- A dedicated support mailbox you can connect to over IMAP/POP3.
- PHP's `imap` extension. The Docker image has it; on your own server install
  `php8.4-imap` (Ubuntu, ondrej PPA) or `php-imap` (AlmaLinux/Rocky, Remi).
  Debian 13 does not package it. Without it the import logs
  `the PHP imap extension is not installed` and does nothing; the rest of
  PNLCS does not need it.

## Tickets without an account, and deleting tickets

Tickets do not only come from signed-in customers. The public **Contact Us**
form opens a ticket for anybody who fills it in, and mail import does the same
for unknown senders when you allow them. These tickets have no client account
behind them, so they are also where spam collects.

- **Support → Tickets → Only tickets without an account** lists just those.
- **Assigned to me**, beside it, lists the tickets assigned to you.
- Tick tickets in the list (or the box in the header for the whole page) and
  press **Delete selected**. A single ticket has a **Delete** button on its
  page.
- **Close selected** closes the ticked tickets instead. The customers are not
  emailed, as when a single ticket is closed.
- Deleting removes the ticket with its replies, notes and attachments. It
  cannot be undone, and it needs the **manage tickets** permission.

To keep spam out in the first place, switch on reCAPTCHA for the contact form
and the ticket form (**Setup → General Settings → reCAPTCHA**) and fill in the
**Ticket Spam Filter**. The contact form can also refuse what comes back faster than a
person could type it, without asking anybody else: set **Minimum seconds
between opening the contact form and sending it** on the same page under
**Security**. It is 0, off, until you set it.
