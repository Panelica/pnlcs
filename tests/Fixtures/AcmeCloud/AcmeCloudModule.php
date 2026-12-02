<?php

declare(strict_types=1);

namespace Tests\Fixtures\AcmeCloud;

use App\Contracts\ModuleAdminPanelInterface;
use App\Contracts\ModuleCapabilitiesInterface;
use App\Contracts\ModuleClientAreaInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleLifecycleInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * The reference module used by the platform documentation, the conformance
 * test and the checker test. It is fictional and never installed.
 */
final class AcmeCloudModule implements
    ServerModuleInterface,
    ModuleConfigProviderInterface,
    ModuleCapabilitiesInterface,
    ModuleAdminPanelInterface,
    ModuleClientAreaInterface,
    ModuleLifecycleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => 'AcmeCloud service created.'];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => 'AcmeCloud service suspended.'];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => 'AcmeCloud service resumed.'];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => 'AcmeCloud service terminated.'];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => 'AcmeCloud password updated.'];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => 'AcmeCloud package updated.'];
    }

    public function usageUpdate(Server $server): array
    {
        return ['updated' => 0, 'errors' => 0];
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
        return 'acmecloud';
    }

    public function configSchema(string $scope): array
    {
        return match ($scope) {
            'server' => [
                ['name' => 'account', 'label' => 'Account', 'type' => 'text', 'required' => true],
                ['name' => 'endpoint', 'label' => 'Endpoint', 'type' => 'url', 'required' => true],
                ['name' => 'timeout', 'label' => 'Timeout', 'type' => 'int', 'default' => 15, 'rules' => ['min:1', 'max:300']],
                ['name' => 'verify_tls', 'label' => 'Verify TLS', 'type' => 'bool', 'default' => true],
            ],
            'product' => [
                ['name' => 'plan', 'label' => 'Plan', 'type' => 'text', 'required' => true],
                ['name' => 'limits.quota_bytes', 'label' => 'Quota', 'type' => 'bytes', 'required' => true, 'rules' => ['min:0']],
            ],
            default => [],
        };
    }

    public function credentialRequirement(): array
    {
        return [
            'kind' => 'api_key',
            'required' => true,
            'label' => 'AcmeCloud API Key',
            'fields' => [
                ['key' => 'api_key', 'label' => 'API Key', 'column' => 'password'],
            ],
        ];
    }

    public function capabilities(): array
    {
        return ['admin_panel', 'service_fields', 'client_area'];
    }

    public function adminAreaPanel(Service $service): ?Htmlable
    {
        return new HtmlString('<div class="acmecloud-panel">AcmeCloud</div>');
    }

    public function adminActions(?Service $service = null): array
    {
        return ['probe' => 'Probe AcmeCloud'];
    }

    public function adminServiceFields(Service $service): array
    {
        return ['acmecloud_region' => 'eu'];
    }

    public function saveAdminServiceFields(Service $service, array $values): void
    {
        // The reference module stores nothing.
    }

    public function clientAreaPanel(Service $service): ?Htmlable
    {
        return new HtmlString('<div class="acmecloud-client">AcmeCloud</div>');
    }

    public function install(): void
    {
    }

    public function upgrade(string $fromVersion): void
    {
    }

    public function uninstall(bool $keepData): void
    {
    }
}
