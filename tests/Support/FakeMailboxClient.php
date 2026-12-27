<?php

namespace Tests\Support;

use App\Contracts\MailboxClientInterface;
use App\Models\TicketDepartment;

class FakeMailboxClient implements MailboxClientInterface
{
    public array $messages = [];

    public array $processed = [];

    public function fetchMessages(TicketDepartment $department, int $limit = 25): array
    {
        return $this->messages;
    }

    public function markProcessed(TicketDepartment $department, string $uid): void
    {
        $this->processed[] = $uid;
    }

    public function disconnect(): void {}
}
