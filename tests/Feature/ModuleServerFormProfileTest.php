<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleServerFormInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use Tests\TestCase;

/**
 * A module that authenticates with one key: the server form should show only
 * the fields it uses, driven by the contract rather than a core module list.
 */
class ProfileTestModule implements ServerModuleInterface, ModuleServerFormInterface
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
        return 'profiletest';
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
}

final class EmptyProfileTestModule extends ProfileTestModule
{
    public function serverFormProfile(): array
    {
        return [];
    }
}

final class ModuleServerFormProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerServer('profiletest', ProfileTestModule::class);
    }

    public function test_a_module_without_a_profile_adds_nothing_to_the_form(): void
    {
        app(ModuleRegistry::class)->registerServer('emptyprofiletest', EmptyProfileTestModule::class);
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.config.servers'))->getContent();

        self::assertStringNotContainsString('"emptyprofiletest":{', $page);
        // The built-in tuning is untouched.
        self::assertStringContainsString('"custom"', $page);
    }

    public function test_the_module_profile_is_rendered_for_the_server_form(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.config.servers'))->getContent();

        self::assertStringContainsString('"profiletest"', $page);
        self::assertStringContainsString('"username":false', $page);
        self::assertStringContainsString('"hash":false', $page);
        self::assertStringContainsString('"nameservers":false', $page);
        self::assertStringContainsString('"passwordLabel":"API Key"', $page);
        self::assertStringContainsString('"port":444', $page);
    }

    public function test_a_profile_is_laid_over_the_defaults_rather_than_replacing_them(): void
    {
        // A profile names only what it changes. Assigning it over the whole
        // entry dropped Username and the labels it did not name.
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.config.servers'))->getContent();

        self::assertStringContainsString('SERVER_TYPE_TUNING[type] = Object.assign({}, SERVER_TYPE_TUNING.custom, SERVER_TYPE_TUNING[type] || {}, profile);', $page);
        self::assertStringNotContainsString('Object.assign(SERVER_TYPE_TUNING, ', $page);
    }
}
