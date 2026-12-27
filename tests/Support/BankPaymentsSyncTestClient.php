<?php

namespace Tests\Support;

use Carbon\CarbonInterface;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Services\BankMailboxClient;

class BankPaymentsSyncTestClient implements BankMailboxClient
{
    /** @var array<int, array{uid: int, raw: string}> */
    public array $messages = [];

    public ?CarbonInterface $since = null;

    public int $limit = 0;

    /** @var array<int, int> */
    public array $seen = [];

    public function test(BankMailbox $mailbox): array
    {
        return ['success' => true, 'message' => 'connected', 'uidvalidity' => 11];
    }

    public function fetch(BankMailbox $mailbox, ?CarbonInterface $since, int $limit): array
    {
        $this->since = $since;
        $this->limit = $limit;

        return ['uidvalidity' => 11, 'messages' => $this->messages, 'error' => null];
    }

    public function markSeen(BankMailbox $mailbox, int $uid): void
    {
        $this->seen[] = $uid;
    }

    public function disconnect(): void {}
}
