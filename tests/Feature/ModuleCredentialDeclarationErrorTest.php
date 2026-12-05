<?php

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;

/*
 * A module whose credential declaration throws used to be cached as
 * ModuleCredential::none(), a non-empty array. Callers read a non-empty
 * descriptor as "the module declares its credentials" and skipped the legacy
 * credential check, so the server was saved with none at all.
 */
final class BrokenCredentialDeclarationModule implements ModuleConfigProviderInterface, ServerModuleInterface
{
    public function create(Service $service): array { return ['success' => true, 'message' => '']; }
    public function suspend(Service $service, string $reason = ''): array { return ['success' => true, 'message' => '']; }
    public function unsuspend(Service $service): array { return ['success' => true, 'message' => '']; }
    public function terminate(Service $service): array { return ['success' => true, 'message' => '']; }
    public function changePassword(Service $service, string $newPassword): array { return ['success' => true, 'message' => '']; }
    public function changePackage(Service $service, array $newPackage): array { return ['success' => true, 'message' => '']; }
    public function usageUpdate(Server $server): array { return []; }
    public function testConnection(Server $server): bool { return true; }
    public function getConfigFields(): array { return []; }
    public function getModuleName(): string { return 'brokencred'; }
    public function configSchema(string $scope): array { return []; }
    public function credentialRequirement(): array { throw new RuntimeException('bad declaration'); }
}

it('treats a credential declaration that throws as no declaration, so the legacy checks still apply', function () {
    $registry = app(ModuleRegistry::class);
    $registry->registerServer('brokencred', BrokenCredentialDeclarationModule::class);

    expect($registry->credentialDescriptor('server', 'brokencred'))->toBe([])
        // and again, from the cache
        ->and($registry->credentialDescriptor('server', 'brokencred'))->toBe([]);
});
