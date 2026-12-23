<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use Modules\Registrars\ResellerClub\ResellerClubRegistrar;
use Tests\TestCase;

final class RegistrarResellerClubSchemaTest extends TestCase
{
    public function test_resellerclub_declares_its_registrar_schema(): void
    {
        $module = new ResellerClubRegistrar;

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

    public function test_the_screen_renders_the_declared_fields(): void
    {
        $admin = Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);

        $page = $this->actingAs($admin, 'admin')
            ->get(route('admin.config.registrars'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[reseller_id]"', $page);
    }
}
