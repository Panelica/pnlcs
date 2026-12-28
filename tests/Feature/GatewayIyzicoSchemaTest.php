<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\GatewayModuleInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\GatewaySettings;
use App\Services\Module\ModulePlatformReport;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Gateways\Iyzico\IyzicoModule;
use Tests\TestCase;

final class GatewayIyzicoSchemaTest extends TestCase
{
    // Each process of a parallel run gets a database of its own only for a
    // test that uses a database trait (tests/TestCase.php).
    use DatabaseTransactions;

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }

    public function test_iyzico_declares_its_gateway_schema(): void
    {
        $module = new IyzicoModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['api_key', 'secret_key', 'sandbox', 'installments', 'payment_group', 'save_cards'],
            array_column($module->configSchema('gateway'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame([], $module->configSchema('ssl'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('gateway'), ConfigScope::Gateway);
        self::assertTrue($fields[1]['secret']);
        self::assertSame('bool', $fields[2]['type']);
        self::assertSame('PRODUCT', $fields[4]['default']);
        self::assertSame(['PRODUCT' => 'PRODUCT', 'LISTING' => 'LISTING', 'SUBSCRIPTION' => 'SUBSCRIPTION', 'OTHER' => 'OTHER'], $fields[4]['options']);

        $legacy = collect($module->getConfigFields())->keyBy('name');
        $schema = collect($module->configSchema('gateway'))->keyBy('name');
        self::assertSame($legacy->keys()->all(), $schema->keys()->all());
        foreach ($legacy as $name => $field) {
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $schema[$name]['type'], $name);
            self::assertSame($field['label'], $schema[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $schema[$name]['required'] ?? false, $name);
            self::assertSame($field['default'] ?? null, $schema[$name]['default'] ?? null, $name);
            self::assertSame($field['options'] ?? null, $schema[$name]['options'] ?? null, $name);
        }
    }

    public function test_the_declared_fields_are_rendered_saved_and_blank_secret_kept(): void
    {
        GatewaySettings::where('gateway', 'iyzico')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[api_key]"', $page);
        self::assertStringContainsString('name="settings[secret_key]"', $page);
        self::assertStringContainsString('name="settings[installments]"', $page);
        self::assertStringContainsString('name="settings[payment_group]"', $page);
        self::assertStringContainsString('name="settings[save_cards]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'iyzico'), [
                'active' => '1',
                'settings' => [
                    'api_key' => 'api_one',
                    'secret_key' => 'secret_one',
                    'sandbox' => '1',
                    'installments' => '1,2,3',
                    'payment_group' => 'LISTING',
                    'save_cards' => '0',
                ],
            ])->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'iyzico'), [
                'active' => '1',
                'settings' => [
                    'api_key' => 'api_two',
                    'secret_key' => '',
                    'sandbox' => '0',
                    'installments' => '1,6',
                    'payment_group' => 'OTHER',
                    'save_cards' => '1',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'api_key')->value('value'))->toBe('api_two')
            ->and(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'secret_key')->value('value'))->toBe('secret_one')
            ->and(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'sandbox')->value('value'))->toBe('0')
            ->and(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'installments')->value('value'))->toBe('1,6')
            ->and(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'payment_group')->value('value'))->toBe('OTHER')
            ->and(GatewaySettings::where('gateway', 'iyzico')->where('setting', 'save_cards')->value('value'))->toBe('1');
    }

    public function test_the_report_lists_iyzico_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'iyzico');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 6], $row['fields']);
    }
}
