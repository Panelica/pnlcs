<?php

namespace Tests\Support;

use App\Contracts\SmsSender;

class SmsProviderTestSender implements SmsSender
{
    public array $sent = [];

    public function send(string $to, string $message): bool
    {
        $this->sent[] = [$to, $message];

        return true;
    }
}
