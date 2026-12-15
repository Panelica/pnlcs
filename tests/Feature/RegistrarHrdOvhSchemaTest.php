<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleOptionSourceInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\RegistrarSettings;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use Modules\Registrars\HRD\HrdRegistrar;
use Modules\Registrars\OVH\OvhRegistrar;
use Tests\TestCase;

/**
 * HRD and OVH declare their registrar configuration on the platform schema;
 * the registrars screen reads it, validates it and stores it in
 * registrar_settings as before.
 */
final class RegistrarHrdOvhSchemaTest extends TestCase
{
    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }

    public function test_hrd_declares_its_registrar_schema(): void
    {
        $module = new HrdRegistrar;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertInstanceOf(ModuleOptionSourceInterface::class, $module);
        self::assertSame(
            ['api_login', 'api_hash', 'api_pass', 'default_ns_group', 'margin_percent', 'csa_field'],
            array_column($module->configSchema('registrar'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame('none', $module->credentialRequirement()['kind']);
        self::assertSame(['contactFieldOptions'], $module->optionSources());

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('registrar'), ConfigScope::Registrar);
        self::assertTrue($fields[1]['secret']);
        self::assertTrue($fields[2]['secret']);
    }

    public function test_ovh_declares_its_registrar_schema(): void
    {
        $module = new OvhRegistrar;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertInstanceOf(ModuleOptionSourceInterface::class, $module);
        self::assertSame(
            ['app_key', 'app_secret', 'consumer_key', 'region', 'subsidiary', 'margin_percent', 'csa_field'],
            array_column($module->configSchema('registrar'), 'name')
        );
        self::assertSame('none', $module->credentialRequirement()['kind']);
        self::assertSame(['contactFieldOptions'], $module->optionSources());

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('registrar'), ConfigScope::Registrar);
        self::assertTrue($fields[1]['secret']);
        self::assertTrue($fields[2]['secret']);
        self::assertSame(['eu' => 'Europe (EU)', 'ca' => 'Canada (CA)', 'us' => 'United States (US)'], $fields[3]['options']);
    }

    public function test_the_screen_renders_the_declared_fields(): void
    {
        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.registrars'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[api_hash]"', $page);
        self::assertStringContainsString('name="settings[consumer_key]"', $page);
        self::assertStringContainsString('name="settings[app_secret]"', $page);
    }

    public function test_a_missing_required_field_is_refused_for_hrd(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'hrd'), [
                'visible' => '1',
                'settings' => ['api_hash' => 'hash', 'api_pass' => 'pass'],
            ])
            ->assertSessionHasErrors('settings');

        self::assertSame(0, RegistrarSettings::where('registrar', 'hrd')->count());
    }

    public function test_the_declared_fields_are_saved_for_ovh(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'ovh'), [
                'visible' => '1',
                'settings' => [
                    'app_key' => 'key',
                    'app_secret' => 'secret',
                    'consumer_key' => 'consumer',
                    'region' => 'ca',
                    'subsidiary' => 'CA',
                    'margin_percent' => '3',
                ],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('ca', RegistrarSettings::where('registrar', 'ovh')->where('setting', 'region')->first()->value);
        self::assertSame('key', RegistrarSettings::where('registrar', 'ovh')->where('setting', 'app_key')->first()->value);
    }
}
