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
use Modules\Gateways\PayPal\PayPalModule;
use Tests\TestCase;

final class GatewayPayPalSchemaTest extends TestCase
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

    public function test_paypal_declares_its_gateway_schema(): void
    {
        $module = new PayPalModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['email', 'client_id', 'client_secret', 'sandbox', 'charge_billing_currency'],
            array_column($module->configSchema('gateway'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame([], $module->configSchema('ssl'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('gateway'), ConfigScope::Gateway);
        self::assertTrue($fields[2]['secret']);
        self::assertSame(['0' => 'Live', '1' => 'Sandbox'], $fields[3]['options']);
        self::assertSame('bool', $fields[4]['type']);
        self::assertNotSame('', $fields[4]['description']);

        $legacy = collect($module->getConfigFields())->keyBy('name');
        $schema = collect($module->configSchema('gateway'))->keyBy('name');
        self::assertSame($legacy->keys()->all(), $schema->keys()->all());
        foreach ($legacy as $name => $field) {
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $schema[$name]['type'], $name);
            self::assertSame($field['label'], $schema[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $schema[$name]['required'] ?? false, $name);
            self::assertSame($field['default'] ?? null, $schema[$name]['default'] ?? null, $name);
            self::assertSame($field['options'] ?? null, $schema[$name]['options'] ?? null, $name);
            self::assertSame($field['description'] ?? null, $schema[$name]['description'] ?? null, $name);
        }
    }

    public function test_the_declared_fields_are_rendered_saved_and_blank_secret_kept(): void
    {
        GatewaySettings::where('gateway', 'paypal')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[email]"', $page);
        self::assertStringContainsString('name="settings[client_id]"', $page);
        self::assertStringContainsString('name="settings[client_secret]"', $page);
        self::assertStringContainsString('name="settings[sandbox]"', $page);
        self::assertStringContainsString('name="settings[charge_billing_currency]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'paypal'), [
                'active' => '1',
                'settings' => [
                    'email' => 'pay@example.test',
                    'client_id' => 'client_one',
                    'client_secret' => 'secret_one',
                    'sandbox' => '1',
                    'charge_billing_currency' => '1',
                ],
            ])->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'paypal'), [
                'active' => '1',
                'settings' => [
                    'email' => '',
                    'client_id' => 'client_two',
                    'client_secret' => '',
                    'sandbox' => '0',
                    'charge_billing_currency' => '0',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'paypal')->where('setting', 'email')->value('value'))->toBe('')
            ->and(GatewaySettings::where('gateway', 'paypal')->where('setting', 'client_id')->value('value'))->toBe('client_two')
            ->and(GatewaySettings::where('gateway', 'paypal')->where('setting', 'client_secret')->value('value'))->toBe('secret_one')
            ->and(GatewaySettings::where('gateway', 'paypal')->where('setting', 'sandbox')->value('value'))->toBe('0')
            ->and(GatewaySettings::where('gateway', 'paypal')->where('setting', 'charge_billing_currency')->value('value'))->toBe('0');
    }

    public function test_the_report_lists_paypal_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'paypal');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 5], $row['fields']);
    }
}
