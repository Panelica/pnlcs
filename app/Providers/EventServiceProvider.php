<?php

namespace App\Providers;

use App\Events\ClientCreated;
use App\Events\InvoiceCreated;
use App\Events\InvoicePaid;
use App\Events\OrderPlaced;
use App\Events\ServiceActivated;
use App\Events\ServiceSuspended;
use App\Events\ServiceUnsuspended;
use App\Events\ServiceTerminated;
use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Listeners\ApplyEmailTemplate;
use App\Listeners\BrandEmailSubject;
use App\Listeners\ApplyUpgradeListener;
use App\Listeners\FulfillAddonsOnPaymentListener;
use App\Listeners\ActivateClientOnServiceActivatedListener;
use App\Listeners\FulfillAddonsOnServiceActivatedListener;
use App\Listeners\AutoAcceptOrderListener;
use App\Listeners\AddPlainTextPart;
use App\Listeners\LogActivityListener;
use App\Listeners\LogSentEmailListener;
use App\Listeners\RecordCronHeartbeat;
use App\Listeners\RenewOnPaymentListener;
use App\Listeners\SendNotificationListener;
use App\Listeners\SuppressMailWhenDisabled;
use App\Listeners\UnsuspendOnPaymentListener;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string|array>>
     */
    protected $listen = [
        // Must stay first: cancels the send when mail is disabled in settings.
        MessageSending::class => [
            SuppressMailWhenDisabled::class,
            ApplyEmailTemplate::class,
            // AFTER the template: the operator's subject is branded too.
            BrandEmailSubject::class,
            // AFTER the subject: the text part is made from the final HTML.
            // Made from the body before the template rewrote it, the customer
            // would get one message in HTML and a different one in text.
            AddPlainTextPart::class,
            // AFTER the template: the id carries the domain of the From
            // address, and a template can set that address.
            \App\Listeners\SetTicketMailMessageId::class,
            // Last: addons see the message exactly as it will be sent.
            \App\Listeners\RunEmailPreSendHook::class,
        ],
        ClientCreated::class => [
            [SendNotificationListener::class, 'handleClientCreated'],
            LogActivityListener::class,
        ],
        OrderPlaced::class => [
            [SendNotificationListener::class, 'handleOrderPlaced'],
            LogActivityListener::class,
        ],
        InvoiceCreated::class => [
            [SendNotificationListener::class, 'handleInvoiceCreated'],
            LogActivityListener::class,
        ],
        InvoicePaid::class => [
            [SendNotificationListener::class, 'handleInvoicePaid'],
            [AutoAcceptOrderListener::class, 'handleInvoicePaid'],
            [RenewOnPaymentListener::class, 'handleInvoicePaid'],
            UnsuspendOnPaymentListener::class,
            [FulfillAddonsOnPaymentListener::class, 'handleInvoicePaid'],
            [ApplyUpgradeListener::class, 'handleInvoicePaid'],
            [\App\Listeners\SettleMassPaymentListener::class, 'handleInvoicePaid'],
            [\App\Listeners\RestoreDomainOnPaymentListener::class, 'handleInvoicePaid'],
            LogActivityListener::class,
        ],
        TicketOpened::class => [
            [SendNotificationListener::class, 'handleTicketOpened'],
            LogActivityListener::class,
        ],
        TicketReplied::class => [
            [SendNotificationListener::class, 'handleTicketReplied'],
            LogActivityListener::class,
        ],
        ServiceActivated::class => [
            [SendNotificationListener::class, 'handleServiceActivated'],
            [FulfillAddonsOnServiceActivatedListener::class, 'handle'],
            [ActivateClientOnServiceActivatedListener::class, 'handle'],
            LogActivityListener::class,
        ],
        ServiceSuspended::class => [
            [SendNotificationListener::class, 'handleServiceSuspended'],
            LogActivityListener::class,
        ],
        // The customer's mail for this is sent by UnsuspendOnPaymentService,
        // whichever path lifts the suspension, not here.
        ServiceUnsuspended::class => [
            LogActivityListener::class,
        ],
        ServiceTerminated::class => [
            [SendNotificationListener::class, 'handleServiceTerminated'],
            // The unit goes back on the shelf of a stock-controlled product.
            \App\Listeners\RestockOnTermination::class,
            LogActivityListener::class,
        ],
        \App\Events\DomainRegistered::class => [LogActivityListener::class],
        \App\Events\DomainRenewed::class => [LogActivityListener::class],
        \App\Events\DomainTransferStarted::class => [LogActivityListener::class],
        \App\Events\DomainExpired::class => [LogActivityListener::class],
        MessageSent::class => [
            LogSentEmailListener::class,
        ],
        ScheduledTaskFinished::class => [
            [RecordCronHeartbeat::class, 'handleFinished'],
        ],
        // A task that throws never reaches the finished event, and a screen
        // that only records successes shows a failing job as merely stale.
        ScheduledTaskFailed::class => [
            [RecordCronHeartbeat::class, 'handleFailed'],
        ],
    ];

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        parent::boot();
    }
}
