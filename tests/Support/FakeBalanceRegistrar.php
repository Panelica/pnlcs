<?php

namespace Tests\Support;

use Modules\Registrars\Manual\ManualRegistrar;

class FakeBalanceRegistrar extends ManualRegistrar
{
    public static float $balance = 0.0;

    public function getBalance(): array
    {
        return ['success' => true, 'try' => self::$balance, 'usd' => self::$balance / 35];
    }
}
