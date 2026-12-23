<?php

namespace App\Events;

use App\Models\Ticket;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TicketReplied
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false,
        // The reply this event is about, when it may carry files of the
        // staff's: the mail attaches that reply's own and nobody else's.
        public ?int $replyId = null,
    ) {}
}
