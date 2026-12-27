<?php

namespace Tests\Support;

use Carbon\CarbonInterface;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Services\BankMailboxClient;

class BankPaymentsMailboxTestClient implements BankMailboxClient
{
    public bool $ok = true;

    public function test(BankMailbox $mailbox): array
    {
        return [
            'success' => $this->ok,
            'message' => $this->ok ? 'connected' : 'failed',
            'uidvalidity' => 7,
        ];
    }

    public function fetch(BankMailbox $mailbox, ?CarbonInterface $since, int $limit): array
    {
        return ['uidvalidity' => 7, 'messages' => [], 'error' => null];
    }

    public function markSeen(BankMailbox $mailbox, int $uid): void {}

    public function disconnect(): void {}
}
