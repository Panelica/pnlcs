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
use Modules\Gateways\Tpay\TpayModule;
use Tests\TestCase;

final class GatewayTpaySchemaTest extends TestCase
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

    public function test_tpay_declares_its_gateway_schema(): void
    {
        $module = new TpayModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['client_id', 'client_secret', 'confirmation_code', 'sandbox'],
            array_column($module->configSchema('gateway'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame([], $module->configSchema('ssl'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('gateway'), ConfigScope::Gateway);
        self::assertFalse($fields[0]['secret']);
        self::assertTrue($fields[1]['secret']);
        self::assertTrue($fields[2]['secret']);
        self::assertSame(['0' => 'Live', '1' => 'Sandbox'], $fields[3]['options']);

        $legacy = collect($module->getConfigFields())->keyBy('name');
        $schema = collect($module->configSchema('gateway'))->keyBy('name');
        self::assertSame($legacy->keys()->all(), $schema->keys()->all());
        foreach ($legacy as $name => $field) {
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $schema[$name]['type'], $name);
            self::assertSame($field['label'], $schema[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $schema[$name]['required'] ?? false, $name);
            self::assertSame($field['options'] ?? null, $schema[$name]['options'] ?? null, $name);
        }
    }

    public function test_the_declared_fields_are_rendered_saved_and_blank_secrets_kept(): void
    {
        GatewaySettings::where('gateway', 'tpay')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[client_id]"', $page);
        self::assertStringContainsString('name="settings[client_secret]"', $page);
        self::assertStringContainsString('name="settings[confirmation_code]"', $page);
        self::assertStringContainsString('name="settings[sandbox]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'tpay'), [
                'active' => '1',
                'settings' => [
                    'client_id' => 'tpay_client_one',
                    'client_secret' => 'tpay_secret_one',
                    'confirmation_code' => 'tpay_code_one',
                    'sandbox' => '1',
                ],
            ])->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'tpay'), [
                'active' => '1',
                'settings' => [
                    'client_id' => 'tpay_client_two',
                    'client_secret' => '',
                    'confirmation_code' => '',
                    'sandbox' => '0',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'tpay')->where('setting', 'client_id')->value('value'))->toBe('tpay_client_two')
            ->and(GatewaySettings::where('gateway', 'tpay')->where('setting', 'client_secret')->value('value'))->toBe('tpay_secret_one')
            ->and(GatewaySettings::where('gateway', 'tpay')->where('setting', 'confirmation_code')->value('value'))->toBe('tpay_code_one')
            ->and(GatewaySettings::where('gateway', 'tpay')->where('setting', 'sandbox')->value('value'))->toBe('0');
    }

    public function test_the_report_lists_tpay_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'tpay');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 4], $row['fields']);
    }
}
