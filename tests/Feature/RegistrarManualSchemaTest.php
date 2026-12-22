<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use Modules\Registrars\Manual\ManualRegistrar;
use Tests\TestCase;

final class RegistrarManualSchemaTest extends TestCase
{
    public function test_manual_declares_its_registrar_schema(): void
    {
        $module = new ManualRegistrar;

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
}
