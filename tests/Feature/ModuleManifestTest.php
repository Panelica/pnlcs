<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleManifestInterface;
use App\Contracts\ModuleOptionSourceInterface;
use App\Contracts\ModuleServerFormInterface;
use App\Contracts\ModuleUsageInterface;
use App\Contracts\ServerModuleInterface;
use App\Contracts\UsageProvider;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleChecker;
use App\Services\Module\ModuleManifestResolver;
use App\Services\Module\ModuleUsage;
use App\Support\Module\ModuleManifest;
use App\Support\Module\ServerFormProfile;
use Tests\TestCase;

/**
 * The legacy contracts, unchanged. Its manifest member does not exist, so the
 * resolver must reproduce exactly what the methods return.
 */
class LegacyManifestTestModule implements ModuleOptionSourceInterface, ModuleServerFormInterface, ModuleUsageInterface, ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => 'ok'];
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
        return 'legacymanifest';
    }

    public function serverFormProfile(): array
    {
        return [
            'username' => false,
            'access_hash' => false,
            'nameservers' => false,
            'password_label' => 'API Key',
            'password_placeholder' => 'key_...',
            'hint' => 'Only the API key is used.',
            'port' => 444,
        ];
    }

    public function optionSources(): array
    {
        return ['listPlans'];
    }

    public function listPlans(): array
    {
        return ['starter' => 'Starter'];
    }

    public function usageMetrics(): array
    {
        return [['key' => 'disk', 'label' => 'Disk', 'unit' => 'bytes']];
    }

    public function usageSnapshot(Service $service): array
    {
        return ['disk' => ['used' => 1024, 'limit' => 2048]];
    }
}

/**
 * Declares a server-form profile on the manifest and keeps the legacy option
 * sources and usage. Proves the resolution is per member, not all-or-nothing.
 */
final class MixedManifestTestModule extends LegacyManifestTestModule implements ModuleManifestInterface
{
    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            serverForm: new ServerFormProfile(username: false, nameservers: false),
            settingsSchema: 'mixed.settings',
        );
    }
}

final class ClientPortManifestTestModule extends LegacyManifestTestModule implements ModuleManifestInterface
{
    public function __construct(private readonly int $port) {}

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(clientPanelPort: $this->port);
    }
}

final class ThrowingManifestTestModule extends LegacyManifestTestModule implements ModuleManifestInterface
{
    public function manifest(): ModuleManifest
    {
        throw new \RuntimeException('declaration is broken');
    }
}

final class ManifestUsageProvider implements UsageProvider
{
    public function metrics(): array
    {
        return [
            ['key' => 'disk', 'label' => 'Disk', 'unit' => 'bytes'],
            ['key' => 'mailboxes', 'label' => 'Mailboxes', 'unit' => 'count'],
        ];
    }

    public function snapshot(Service $service): array
    {
        return [
            'disk' => ['used' => 1024, 'limit' => 2048],
            'mailboxes' => ['used' => 3, 'limit' => 10],
        ];
    }
}

final class ManifestTestModule implements ModuleManifestInterface
{
    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            usage: new ManifestUsageProvider,
            optionSources: ['listPlans'],
        );
    }

    public function listPlans(): array
    {
        return ['starter' => 'Starter'];
    }
}

final class BadManifestOptionSourceTestModule extends LegacyManifestTestModule implements ModuleManifestInterface
{
    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(optionSources: ['notPublic']);
    }

    private function notPublic(): array
    {
        return [];
    }
}

final class ModuleManifestTest extends TestCase
{
    public function test_a_legacy_module_resolves_to_exactly_what_it_returns(): void
    {
        $module = new LegacyManifestTestModule;
        $service = new Service;

        $manifest = app(ModuleManifestResolver::class)->for($module);

        self::assertSame($module->serverFormProfile(), $manifest->serverForm?->toArray());
        self::assertSame($module->optionSources(), $manifest->optionSources);
        self::assertSame($module->usageMetrics(), $manifest->usage?->metrics());
        self::assertSame($module->usageSnapshot($service), $manifest->usage?->snapshot($service));
        self::assertNull($manifest->settingsSchema);
    }

    public function test_the_manifest_wins_member_by_member_and_legacy_fills_the_gaps(): void
    {
        $module = new MixedManifestTestModule;

        $manifest = app(ModuleManifestResolver::class)->for($module);

        // Declared on the manifest: the typed profile, not the legacy array.
        self::assertSame(false, $manifest->serverForm?->username);
        self::assertSame(false, $manifest->serverForm?->nameservers);
        self::assertNull($manifest->serverForm?->port);
        self::assertSame('mixed.settings', $manifest->settingsSchema);

        // Not declared on the manifest: the legacy contracts still answer.
        self::assertSame($module->optionSources(), $manifest->optionSources);
        self::assertNotNull($manifest->usage);
        self::assertSame($module->usageMetrics(), $manifest->usage?->metrics());
    }

    public function test_a_client_panel_port_is_read_from_the_manifest_and_range_checked(): void
    {
        $resolver = app(ModuleManifestResolver::class);

        self::assertSame(2083, $resolver->for(new ClientPortManifestTestModule(2083))->clientPanelPort);
        self::assertNull($resolver->for(new ClientPortManifestTestModule(0))->clientPanelPort);
        self::assertNull($resolver->for(new ClientPortManifestTestModule(70000))->clientPanelPort);

        // Not declared, on a manifest or by a legacy module: the server's port stands.
        self::assertNull($resolver->for(new MixedManifestTestModule)->clientPanelPort);
        self::assertNull($resolver->for(new LegacyManifestTestModule)->clientPanelPort);
    }

    public function test_a_throwing_manifest_falls_back_to_the_legacy_contracts(): void
    {
        $module = new ThrowingManifestTestModule;

        $manifest = app(ModuleManifestResolver::class)->for($module);

        self::assertSame($module->serverFormProfile(), $manifest->serverForm?->toArray());
        self::assertSame($module->optionSources(), $manifest->optionSources);
        self::assertNotNull($manifest->usage);
    }

    public function test_usage_reads_through_the_manifest_provider(): void
    {
        $usage = app(ModuleUsage::class);
        $module = new ManifestTestModule;

        self::assertSame(2, count($usage->metrics($module)));
        self::assertSame(
            ['disk' => ['used' => 1024, 'limit' => 2048], 'mailboxes' => ['used' => 3, 'limit' => 10]],
            $usage->snapshot($module, new Service),
        );
    }

    public function test_the_checker_reports_a_manifest_option_source_with_an_unsafe_shape(): void
    {
        $issues = app(ModuleChecker::class)->checkClass('server', 'badmanifest', BadManifestOptionSourceTestModule::class);

        self::assertStringContainsString('manifest option source [notPublic] has an unsafe shape', implode(' ', $issues));
    }
}
