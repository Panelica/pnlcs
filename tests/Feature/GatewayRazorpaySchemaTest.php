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
use Modules\Gateways\Razorpay\RazorpayModule;
use Tests\TestCase;

final class GatewayRazorpaySchemaTest extends TestCase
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

    public function test_razorpay_declares_its_gateway_schema(): void
    {
        $module = new RazorpayModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['key_id', 'key_secret', 'webhook_secret', 'test_mode'],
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
        self::assertSame('bool', $fields[3]['type']);

        $legacy = collect($module->getConfigFields())->keyBy('name');
        $schema = collect($module->configSchema('gateway'))->keyBy('name');
        self::assertSame($legacy->keys()->all(), $schema->keys()->all());
        foreach ($legacy as $name => $field) {
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $schema[$name]['type'], $name);
            self::assertSame($field['label'], $schema[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $schema[$name]['required'] ?? false, $name);
            self::assertSame($field['default'] ?? null, $schema[$name]['default'] ?? null, $name);
        }
    }

    public function test_the_declared_fields_are_rendered_saved_and_blank_secrets_kept(): void
    {
        GatewaySettings::where('gateway', 'razorpay')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[key_id]"', $page);
        self::assertStringContainsString('name="settings[key_secret]"', $page);
        self::assertStringContainsString('name="settings[webhook_secret]"', $page);
        self::assertStringContainsString('name="settings[test_mode]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'razorpay'), [
                'active' => '1',
                'settings' => [
                    'key_id' => 'rzp_key_one',
                    'key_secret' => 'rzp_secret_one',
                    'webhook_secret' => 'rzp_webhook_one',
                    'test_mode' => '0',
                ],
            ])->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'razorpay'), [
                'active' => '1',
                'settings' => [
                    'key_id' => 'rzp_key_two',
                    'key_secret' => '',
                    'webhook_secret' => '',
                    'test_mode' => '1',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'razorpay')->where('setting', 'key_id')->value('value'))->toBe('rzp_key_two')
            ->and(GatewaySettings::where('gateway', 'razorpay')->where('setting', 'key_secret')->value('value'))->toBe('rzp_secret_one')
            ->and(GatewaySettings::where('gateway', 'razorpay')->where('setting', 'webhook_secret')->value('value'))->toBe('rzp_webhook_one')
            ->and(GatewaySettings::where('gateway', 'razorpay')->where('setting', 'test_mode')->value('value'))->toBe('1');
    }

    public function test_the_report_lists_razorpay_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'razorpay');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 4], $row['fields']);
    }
}
