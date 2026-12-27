<?php

namespace Tests\Support;

use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;

class AlwaysFailingServerModule implements ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => false, 'message' => 'boom'];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => false];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => false];
    }

    public function terminate(Service $service): array
    {
        return ['success' => false];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => false];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => false];
    }

    public function usageUpdate(Server $server): array
    {
        return [];
    }

    public function testConnection(Server $server): bool
    {
        return false;
    }

    public function getConfigFields(): array
    {
        return [];
    }

    public function getModuleName(): string
    {
        return 'Always Failing';
    }
}
