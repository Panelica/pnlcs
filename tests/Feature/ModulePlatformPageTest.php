<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Services\Module\ModuleRegistry;
use App\Support\Module\ConfigScope;
use Mockery;
use Tests\Fixtures\AcmeCloud\AcmeCloudModule;
use Tests\TestCase;

final class ModulePlatformPageTest extends TestCase
{
    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }

    public function test_the_page_lists_every_module_type(): void
    {
        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.modules.platform'))
            ->assertOk()
            ->getContent();

        foreach (['server', 'gateway', 'registrar', 'ssl'] as $type) {
            self::assertStringContainsString(__('admin.modules.type_'.$type), $page);
        }

        self::assertStringContainsString('data-module="server/custom"', $page);
        self::assertStringContainsString(__('admin.module_platform.legacy'), $page);
    }

    public function test_a_module_on_the_legacy_configuration_path_still_shows_what_its_manifest_declares(): void
    {
        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.modules.platform'))
            ->assertOk()
            ->getContent();

        // cPanel keeps the standard credential fields, and declares its server
        // form and its usage metrics in the manifest.
        self::assertMatchesRegularExpression('#data-module="server/cpanel".*?data-declares="form[^"]*usage[^"]*"#s', $page);
        // A module that declares nothing says so.
        self::assertMatchesRegularExpression('#data-module="server/custom".*?data-declares=""#s', $page);

        $this->artisan('module:migration-status', ['--type' => 'server'])
            ->expectsOutputToContain('Manifest declares')
            ->assertSuccessful();
    }

    public function test_it_marks_a_platform_module_with_its_fields_and_capabilities(): void
    {
        $registry = Mockery::mock(ModuleRegistry::class)->shouldIgnoreMissing();
        $registry->shouldReceive('classesOf')
            ->andReturnUsing(fn (string $type): array => $type === 'server'
                ? ['acmecloud' => AcmeCloudModule::class]
                : []);
        $registry->shouldReceive('isDiscovered')->andReturnFalse();
        $registry->shouldReceive('configFields')
            ->andReturnUsing(fn (string $type, string $name, ConfigScope $scope): array => match ($scope) {
                ConfigScope::Server => [['name' => 'account'], ['name' => 'endpoint']],
                ConfigScope::Product => [['name' => 'plan']],
                default => [],
            });

        $this->app->instance(ModuleRegistry::class, $registry);

        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.modules.platform'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('data-module="server/acmecloud"', $page);
        self::assertStringContainsString(__('admin.module_platform.platform'), $page);
        self::assertStringContainsString(__('admin.module_platform.summary', ['platform' => 1, 'total' => 1]), $page);
        self::assertStringContainsString(__('admin.module_platform.scope_server').': 2', $page);
        self::assertStringContainsString(__('admin.module_platform.scope_product').': 1', $page);
        self::assertStringContainsString('admin_panel', $page);
    }

    public function test_a_staff_member_without_the_settings_permission_cannot_open_it(): void
    {
        $role = AdminRole::factory()->create(['name' => 'Read only', 'permissions' => []]);
        $admin = Admin::factory()->create(['role_id' => $role->id]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.config.modules.platform'))
            ->assertForbidden();
    }
}
