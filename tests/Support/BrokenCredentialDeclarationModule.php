<?php

namespace Tests\Support;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;
use RuntimeException;

final class BrokenCredentialDeclarationModule implements ModuleConfigProviderInterface, ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => ''];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => ''];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => ''];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => ''];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => ''];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => ''];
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
        return 'brokencred';
    }

    public function configSchema(string $scope): array
    {
        return [];
    }

    public function credentialRequirement(): array
    {
        throw new RuntimeException('bad declaration');
    }
}
