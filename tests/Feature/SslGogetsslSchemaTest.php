<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\SslModuleSettings;
use App\Services\Module\ModulePlatformReport;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use Modules\Ssl\GoGetSSL\GoGetSslModule;
use Tests\TestCase;

/**
 * GoGetSSL declares its SSL configuration on the platform schema; the SSL
 * modules screen reads it, validates it and stores it in ssl_module_settings
 * as before.
 */
final class SslGogetsslSchemaTest extends TestCase
{
    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }

    public function test_gogetssl_declares_its_ssl_schema(): void
    {
        $module = new GoGetSslModule;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['api_username', 'api_password'],
            array_column($module->configSchema('ssl'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('ssl'), ConfigScope::Ssl);
        self::assertFalse($fields[0]['secret']);
        self::assertTrue($fields[1]['secret']);
        self::assertSame([
            'api_username' => ['label' => 'API Username', 'type' => 'text', 'required' => true],
            'api_password' => ['label' => 'API Password', 'type' => 'password', 'required' => true],
        ], $module->getConfigFields());
    }

    public function test_the_screen_renders_the_declared_fields(): void
    {
        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.sslModules'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[api_username]"', $page);
        self::assertStringContainsString('name="settings[api_password]"', $page);
    }

    public function test_a_missing_required_field_is_refused_for_gogetssl(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.updateSslModuleSettings', 'gogetssl'), [
                'settings' => ['api_username' => 'me'],
            ])
            ->assertSessionHasErrors('settings');

        self::assertSame(0, SslModuleSettings::where('module', 'gogetssl')->count());
    }

    public function test_the_declared_fields_are_saved_and_the_password_is_kept_when_blank(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.updateSslModuleSettings', 'gogetssl'), [
                'settings' => ['api_username' => 'me', 'api_password' => 'secret'],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('me', SslModuleSettings::getForModule('gogetssl')['api_username']);
        self::assertSame('secret', SslModuleSettings::getForModule('gogetssl')['api_password']);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.updateSslModuleSettings', 'gogetssl'), [
                'settings' => ['api_username' => 'me2', 'api_password' => ''],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('me2', SslModuleSettings::getForModule('gogetssl')['api_username']);
        self::assertSame('secret', SslModuleSettings::getForModule('gogetssl')['api_password']);
    }

    public function test_the_report_lists_gogetssl_on_the_platform_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'ssl' && $row['name'] === 'gogetssl');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['ssl' => 2], $row['fields']);
    }
}
