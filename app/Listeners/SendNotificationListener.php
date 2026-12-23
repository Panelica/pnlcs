<?php

namespace App\Listeners;

use App\Events\ClientCreated;
use App\Events\InvoiceCreated;
use App\Events\InvoicePaid;
use App\Events\OrderPlaced;
use App\Events\ServiceActivated;
use App\Events\ServiceSuspended;
use App\Events\ServiceTerminated;
use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\AccountSignupMail;
use App\Mail\InvoiceCreatedMail;
use App\Mail\InvoicePaidMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\ServiceSuspensionMail;
use App\Mail\ServiceTerminationMail;
use App\Mail\ServiceWelcomeMail;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AddonManager;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendNotificationListener
{
    public function handleClientCreated(ClientCreated $event): void
    {
        // A sign-up whose address is not proven yet gets the verification mail
        // only: anyone can type a stranger's address into the form. The welcome
        // goes out when the address is verified (sendDeferredWelcome).
        $awaitingVerification = $event->client->users()
            ->where('signup_verification_pending', true)
            ->whereNull('email_verified_at')
            ->exists();

        try {
            if ($event->client->email && ! $awaitingVerification) {
                Mail::to($event->client->email)->queue(new AccountSignupMail($event->client));
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: ClientCreated email failed', ['error' => $e->getMessage()]);
        }

        $this->dispatchNotification('client.created', [
            'event_type' => 'client.created',
            'subject' => 'New Client Registered',
            'message' => "New client registered: {$event->client->first_name} {$event->client->last_name} ({$event->client->email})",
            'client_id' => $event->client->id,
        ]);
    }

    /** The welcome held back at sign-up, sent once the login's address is proven. */
    public function sendDeferredWelcome(User $user): void
    {
        $user->forceFill(['signup_verification_pending' => false])->saveQuietly();

        $owned = Client::whereHas('users', fn ($login) => $login->where('users.id', $user->id)->where('user_client.owner', true))->get();

        foreach ($owned as $client) {
            try {
                if ($client->email) {
                    Mail::to($client->email)->queue(new AccountSignupMail($client));
                }
            } catch (\Throwable $e) {
                Log::error('SendNotification: deferred welcome email failed', ['error' => $e->getMessage()]);
            }
        }
    }

    public function handleOrderPlaced(OrderPlaced $event): void
    {
        try {
            $email = $event->order->client?->email;
            if ($email) {
                Mail::to($email)->queue(new OrderConfirmationMail($event->order));
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: OrderPlaced email failed', ['error' => $e->getMessage()]);
        }

        $this->dispatchNotification('order.placed', [
            'event_type' => 'order.placed',
            'subject' => 'New Order Placed',
            'message' => "Order #{$event->order->order_num} placed by {$event->order->client?->first_name} {$event->order->client?->last_name}",
            'order_id' => $event->order->id,
            'order_num' => $event->order->order_num,
        ]);
    }

    public function handleInvoiceCreated(InvoiceCreated $event): void
    {
        // When KSeF is active, a VAT invoice is emailed once its KSeF number
        // is assigned (KsefInvoiceIssuedMail, with the QR-verified PDF). The
        // un-numbered PDF sent here would be a duplicate, so skip it.
        // Proformas are never submitted to KSeF and keep the normal email.
        $ksefActive = app(AddonManager::class)->isActive('ksef');
        $isVat = ($event->invoice->type ?? 'vat') === 'vat';

        if (! ($isVat && $ksefActive) && ! ($this->combinedProformaEmailEnabled() && $this->isVatFromProforma($event->invoice))) {
            try {
                $email = $event->invoice->client?->billingEmail();
                if ($email) {
                    Mail::to($email)->queue(new InvoiceCreatedMail($event->invoice));
                }
            } catch (\Throwable $e) {
                Log::error('SendNotification: InvoiceCreated email failed', ['error' => $e->getMessage()]);
            }
        }

        $this->dispatchNotification('invoice.created', [
            'event_type' => 'invoice.created',
            'subject' => 'Invoice Created',
            'message' => "Invoice #{$event->invoice->invoice_num} created for {$event->invoice->client?->first_name} {$event->invoice->client?->last_name} — ".money_fmt($event->invoice->total),
            'invoice_id' => $event->invoice->id,
        ]);
    }

    public function handleInvoicePaid(InvoicePaid $event): void
    {
        if (! $this->paidEmailComesFromProformaFlow($event->invoice)) {
            try {
                $email = $event->invoice->client?->billingEmail();
                if ($email) {
                    Mail::to($email)->queue(new InvoicePaidMail($event->invoice, $event->transactionId));
                }
            } catch (\Throwable $e) {
                Log::error('SendNotification: InvoicePaid email failed', ['error' => $e->getMessage()]);
            }
        }

        $this->dispatchNotification('invoice.paid', [
            'event_type' => 'invoice.paid',
            'subject' => 'Invoice Paid',
            'message' => "Invoice #{$event->invoice->invoice_num} paid — ".money_fmt($event->invoice->total),
            'invoice_id' => $event->invoice->id,
            'transaction_id' => $event->transactionId,
        ]);
    }

    /**
     * A VAT invoice issued from a proforma gets the combined proforma-paid
     * email from the proforma hook instead of a separate invoice-created mail.
     */
    private function isVatFromProforma(Invoice $invoice): bool
    {
        return ($invoice->type ?? 'vat') === 'vat' && $invoice->source_invoice_id !== null;
    }

    private function combinedProformaEmailEnabled(): bool
    {
        return Setting::get('ProformaCombinedPaidEmail', '0') === '1';
    }

    /**
     * The paid email for a normal proforma is sent by the proforma hook with
     * the VAT invoice attached when the combined option is on. A top-up has no
     * VAT invoice, so it keeps the ordinary paid email. The VAT invoice itself
     * is covered by the combined message as well.
     */
    private function paidEmailComesFromProformaFlow(Invoice $invoice): bool
    {
        if (! $this->combinedProformaEmailEnabled()) {
            return false;
        }

        if ($invoice->isProforma()) {
            return ! $invoice->items()->where('type', 'AddFunds')->exists();
        }

        return $this->isVatFromProforma($invoice);
    }

    public function handleTicketOpened(TicketOpened $event): void
    {
        try {
            if ($event->ticket->email) {
                Mail::to($event->ticket->email)->queue(new TicketOpenedMail($event->ticket, false, $event->isAdmin));
            }
            if (! $event->isAdmin) {
                $adminEmail = Setting::get('Email', null);
                if ($adminEmail) {
                    Mail::to($adminEmail)->queue(new TicketOpenedMail($event->ticket, true));
                }
                foreach ($this->departmentStaffEmails($event->ticket, $adminEmail, fn (Admin $admin) => $admin->ticket_notifications) as $staffEmail) {
                    Mail::to($staffEmail)->queue(new TicketOpenedMail($event->ticket, true, toStaff: true));
                }
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: TicketOpened email failed', ['error' => $e->getMessage()]);
        }

        $reference = $this->ticketReference($event->ticket);

        $this->dispatchNotification('ticket.opened', [
            'event_type' => 'ticket.opened',
            'subject' => 'New Ticket Opened',
            'message' => "Ticket #{$reference}: {$event->ticket->title}",
            'ticket_id' => $event->ticket->id,
        ]);
    }

    /**
     * The staff who asked to hear about this in the ticket's department.
     *
     * Set on the staff form: the departments a member of staff handles, and
     * whether new tickets and client replies there are emailed to them, each
     * with its own switch. Nobody is in a department until somebody is put
     * there, so the company address alone is told until then, as before. That
     * address is not mailed twice.
     *
     * @param  callable(Admin): bool  $asked
     * @return list<string>
     */
    private function departmentStaffEmails(Ticket $ticket, ?string $alreadyTold, callable $asked): array
    {
        if (! $ticket->department_id) {
            return [];
        }

        $told = [strtolower(trim((string) $alreadyTold))];
        $emails = [];

        $staff = Admin::where('is_disabled', false)
            ->whereNotNull('email')
            ->get()
            ->filter($asked);

        foreach ($staff as $admin) {
            $address = strtolower(trim($admin->email));

            if ($address === '' || ! $admin->handlesDepartment((int) $ticket->department_id) || in_array($address, $told, true)) {
                continue;
            }

            $told[] = $address;
            $emails[] = $admin->email;
        }

        return $emails;
    }

    public function handleTicketReplied(TicketReplied $event): void
    {
        try {
            if ($event->isStaffReply) {
                if ($event->ticket->email) {
                    Mail::to($event->ticket->email)->queue(new TicketReplyMail($event->ticket, $event->replyMessage, true, $event->replyId));
                }
            } else {
                $adminEmail = Setting::get('Email', null);
                if ($adminEmail) {
                    Mail::to($adminEmail)->queue(new TicketReplyMail($event->ticket, $event->replyMessage, false));
                }
                // An opt-in of its own, off by default: replies are many more
                // mails than new tickets, and nobody asked for them yet.
                foreach ($this->departmentStaffEmails($event->ticket, $adminEmail, fn (Admin $admin) => $admin->preferences['ticket_reply_notifications'] ?? false) as $staffEmail) {
                    Mail::to($staffEmail)->queue(new TicketReplyMail($event->ticket, $event->replyMessage, toStaff: true));
                }
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: TicketReplied email failed', ['error' => $e->getMessage()]);
        }

        $reference = $this->ticketReference($event->ticket);

        $this->dispatchNotification('ticket.replied', [
            'event_type' => 'ticket.replied',
            'subject' => 'Ticket Reply',
            'message' => "Ticket #{$reference} received a ".($event->isStaffReply ? 'staff' : 'client').' reply',
            'ticket_id' => $event->ticket->id,
        ]);
    }

    public function handleServiceActivated(ServiceActivated $event): void
    {
        try {
            $email = $event->service->client?->email;
            if ($email) {
                Mail::to($email)->queue(new ServiceWelcomeMail($event->service));
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: ServiceActivated email failed', ['error' => $e->getMessage()]);
        }

        $this->dispatchNotification('service.activated', [
            'event_type' => 'service.activated',
            'subject' => 'Service Activated',
            'message' => "Service #{$event->service->id} ({$event->service->domain}) activated for {$event->service->client?->first_name} {$event->service->client?->last_name}",
            'service_id' => $event->service->id,
        ]);
    }

    public function handleServiceSuspended(ServiceSuspended $event): void
    {
        try {
            $email = $event->service->client?->email;
            if ($email) {
                Mail::to($email)->queue(new ServiceSuspensionMail($event->service, $event->reason));
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: ServiceSuspended email failed', ['error' => $e->getMessage()]);
        }

        $this->dispatchNotification('service.suspended', [
            'event_type' => 'service.suspended',
            'subject' => 'Service Suspended',
            'message' => "Service #{$event->service->id} ({$event->service->domain}) suspended: {$event->reason}",
            'service_id' => $event->service->id,
        ]);
    }

    public function handleServiceTerminated(ServiceTerminated $event): void
    {
        try {
            $email = $event->service->client?->email;
            if ($email) {
                Mail::to($email)->queue(new ServiceTerminationMail($event->service));
            }
        } catch (\Throwable $e) {
            Log::error('SendNotification: ServiceTerminated email failed', ['error' => $e->getMessage()]);
        }

        $this->dispatchNotification('service.terminated', [
            'event_type' => 'service.terminated',
            'subject' => 'Service Terminated',
            'message' => "Service #{$event->service->id} ({$event->service->domain}) terminated for {$event->service->client?->first_name} {$event->service->client?->last_name}",
            'service_id' => $event->service->id,
        ]);
    }

    /**
     * The ticket number the operator will recognise.
     *
     * The mail subject, the mail body, the ticket list and the ticket page all
     * refer to a ticket by its tid; only these alerts used the row id, handing
     * whoever reads them a reference that matches nothing they can search for.
     */
    private function ticketReference(Ticket $ticket): string
    {
        return (string) ($ticket->tid ?: $ticket->id);
    }

    /**
     * Dispatch to NotificationService for slack/webhook channels.
     * Wrapped in try/catch — failures here must never break email flow.
     */
    private function dispatchNotification(string $eventType, array $data): void
    {
        try {
            app(NotificationService::class)->dispatch($eventType, $data);
        } catch (\Throwable $e) {
            Log::error("NotificationService dispatch failed for {$eventType}", ['error' => $e->getMessage()]);
        }
    }
}
