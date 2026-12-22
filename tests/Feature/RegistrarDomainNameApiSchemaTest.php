<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\RegistrarSettings;
use Modules\Registrars\DomainNameApi\DomainNameApiRegistrar;
use Tests\TestCase;

final class RegistrarDomainNameApiSchemaTest extends TestCase
{
    public function test_domainnameapi_declares_its_registrar_schema(): void
    {
        $module = new DomainNameApiRegistrar;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame([], $module->configSchema('server'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $legacy = $module->getConfigFields();
        $schema = $module->configSchema('registrar');

        self::assertSame(array_column($legacy, 'name'), array_column($schema, 'name'));

        foreach ($legacy as $index => $field) {
            $declared = $schema[$index];
            self::assertSame($field['label'], $declared['label'], $field['name']);
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $declared['type'], $field['name']);
            self::assertSame((bool) ($field['required'] ?? false), (bool) ($declared['required'] ?? false), $field['name']);
        }
    }

    public function test_the_test_key_alone_is_enough_on_the_test_environment(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.registrars.settings.update', 'domainnameapi'), [
                'visible' => '1',
                'settings' => ['reseller_id' => 'uuid-1', 'api_key' => '', 'api_key_test' => 'ote-key', 'test_mode' => '1', 'ns1' => '', 'ns2' => ''],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('ote-key', RegistrarSettings::where('registrar', 'domainnameapi')->where('setting', 'api_key_test')->first()->value);
    }

    public function test_the_screen_renders_the_declared_fields(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin, 'admin')
            ->get(route('admin.config.registrars'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[ns1]"', $page);
    }
}
