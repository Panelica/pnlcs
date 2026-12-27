<?php

namespace Tests\Support;

use App\Models\Service;
use Modules\Servers\Custom\CustomModule;

class RenewingTestModule extends CustomModule
{
    public static array $calls = [];

    public static bool $refuse = false;

    public function renew(Service $service): array
    {
        self::$calls[] = ['id' => $service->id, 'due' => $service->fresh()->next_due_date?->toDateString()];

        return self::$refuse ? ['success' => false, 'message' => 'vendor balance too low'] : ['success' => true, 'message' => 'renewed'];
    }

    public function getModuleName(): string
    {
        return 'renewingtest';
    }
}
