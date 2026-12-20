# Mailbox Usage Warning

A mailbox that reaches its size limit refuses new mail, and the customer finds
out from whoever could not write to them. With this warning on, PNLCS reads
how full the mailboxes of each hosting service are and emails the customer
while there is still room.

It is off by default. Turn it on under **Setup → General Settings →
Automation → Warn customers about full mailboxes at**, choosing the share of
the limit (70% to 95%) at which a mailbox counts as nearly full.

## What the customer receives

One email per service, to the account's address, listing only the mailboxes
that crossed the threshold: address, space used, limit and percentage, fullest
first. It explains that a full mailbox refuses new messages and suggests
deleting or archiving old mail.

The text is the **Mailbox Usage Warning** email template (**Setup → Email
Templates**), so you can reword it or switch it off. Its merge fields are
`{client_name}`, `{product_name}`, `{service_domain}`, `{mailbox_list}` (one
line per mailbox) and `{CompanyName}`.

## When it is sent

`pnlcs:mailbox-usage` runs once a day (08:30) and reads the active services
whose server module reports mailboxes.

- A mailbox is told **once** when it crosses the threshold. It is told again
  only after it dropped at least 5 points under the threshold and crossed it
  again, so a mailbox hovering around the line does not produce an email a
  day.
- A mailbox that crosses later than the others gets its own email; the ones
  already told are not repeated in it.
- Mailboxes **without a size limit** are never warned about.
- Suspended, cancelled and terminated services are not read.
- If a server does not answer, nothing is changed for its services and they
  are read again the next day.

To see what a run would send without sending or storing anything:

```bash
php artisan pnlcs:mailbox-usage --dry-run
```

## Which servers report mailboxes

| Module | Mailboxes read |
|---|---|
| Plesk | The mailboxes of the subscription: its main domain and the domains added to it. A mailbox left at the default size has the subscription's mailbox size limit. Needs the subscription id PNLCS stores when it creates or links the subscription. |

Other modules are skipped. A module joins by implementing
`App\Contracts\MailboxUsageProvider`: one method, `mailboxUsage(Service)`,
returning each mailbox's address, bytes used and limit in bytes (0 for no
limit), or `null` when the server gave no answer.
