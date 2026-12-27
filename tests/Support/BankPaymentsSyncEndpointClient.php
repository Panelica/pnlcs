<?php

namespace Tests\Support;

use Carbon\CarbonInterface;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Services\BankMailboxClient;

class BankPaymentsSyncEndpointClient implements BankMailboxClient
{
    public function test(BankMailbox $mailbox): array
    {
        return ['success' => true, 'message' => 'connected', 'uidvalidity' => 12];
    }

    public function fetch(BankMailbox $mailbox, ?CarbonInterface $since, int $limit): array
    {
        return [
            'uidvalidity' => 12,
            'messages' => [[
                'uid' => 21,
                'raw' => file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-incoming-transfer.eml')),
            ]],
            'error' => null,
        ];
    }

    public function markSeen(BankMailbox $mailbox, int $uid): void {}

    public function disconnect(): void {}
}
