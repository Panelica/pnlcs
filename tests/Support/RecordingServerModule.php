<?php

namespace Tests\Support;

use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;

class RecordingServerModule implements ServerModuleInterface
{
    public static array $calls = [];

    public function create(Service $service): array
    {
        self::$calls[] = 'create';

        return ['success' => true];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        self::$calls[] = 'suspend';

        return ['success' => true];
    }

    public function unsuspend(Service $service): array
    {
        self::$calls[] = 'unsuspend';

        return ['success' => true];
    }

    public function terminate(Service $service): array
    {
        self::$calls[] = 'terminate';

        return ['success' => true];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true];
    }

    public function usageUpdate(Server $server): array
    {
        return [];
    }

    public function testConnection(Server $server): bool
    {
        return true;
    }

    public function getConfigFields(): array
    {
        return [];
    }

    public function getModuleName(): string
    {
        return 'Recorder';
    }
}
