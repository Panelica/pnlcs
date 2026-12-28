<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\GatewayModuleInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\GatewaySettings;
use App\Services\Module\ModulePlatformReport;
use App\Services\Module\ModuleRegistry;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Gateways\Stripe\StripeModule;
use Tests\TestCase;

/**
 * Stripe declares its gateway configuration on the platform schema; the
 * gateway screen reads it, validates it and stores it in gateway_settings as
 * before.
 */
final class GatewayStripeSchemaTest extends TestCase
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

    public function test_stripe_declares_its_gateway_schema(): void
    {
        $module = new StripeModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['publishable_key', 'secret_key', 'webhook_secret', 'charge_billing_currency'],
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
            $expectedType = $field['type'] === 'yesno' ? 'bool' : $field['type'];
            self::assertSame($expectedType, $schema[$name]['type'], $name);
            self::assertSame($field['label'], $schema[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $schema[$name]['required'] ?? false, $name);
            self::assertSame($field['default'] ?? null, $schema[$name]['default'] ?? null, $name);
            self::assertSame($field['description'] ?? null, $schema[$name]['description'] ?? null, $name);
        }
    }

    public function test_the_screen_renders_the_declared_fields(): void
    {
        GatewaySettings::where('gateway', 'stripe')->delete();

        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.gateways'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[publishable_key]"', $page);
        self::assertStringContainsString('name="settings[secret_key]"', $page);
        self::assertStringContainsString('name="settings[webhook_secret]"', $page);
        self::assertStringContainsString('name="settings[charge_billing_currency]"', $page);
    }

    public function test_the_declared_fields_are_saved_and_blank_secrets_kept(): void
    {
        GatewaySettings::where('gateway', 'stripe')->delete();
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'stripe'), [
                'active' => '1',
                'settings' => [
                    'publishable_key' => 'pk_live_one',
                    'secret_key' => 'sk_live_one',
                    'webhook_secret' => 'whsec_one',
                    'charge_billing_currency' => '1',
                ],
            ])
            ->assertRedirect();

        expect(GatewaySettings::where('gateway', 'stripe')->where('setting', 'publishable_key')->value('value'))->toBe('pk_live_one')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'secret_key')->value('value'))->toBe('sk_live_one')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'webhook_secret')->value('value'))->toBe('whsec_one')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'charge_billing_currency')->value('value'))->toBe('1');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'stripe'), [
                'active' => '1',
                'settings' => [
                    'publishable_key' => 'pk_live_two',
                    'secret_key' => '',
                    'webhook_secret' => '',
                    'charge_billing_currency' => '0',
                ],
            ])
            ->assertRedirect();

        expect(GatewaySettings::where('gateway', 'stripe')->where('setting', 'publishable_key')->value('value'))->toBe('pk_live_two')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'secret_key')->value('value'))->toBe('sk_live_one')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'webhook_secret')->value('value'))->toBe('whsec_one')
            ->and(GatewaySettings::where('gateway', 'stripe')->where('setting', 'charge_billing_currency')->value('value'))->toBe('0');
    }

    public function test_an_invalid_declared_value_is_refused(): void
    {
        GatewaySettings::where('gateway', 'stripe')->delete();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.gateways.settings.update', 'stripe'), [
                'active' => '1',
                'settings' => [
                    'publishable_key' => 'pk_live_one',
                    'secret_key' => 'sk_live_one',
                    'charge_billing_currency' => 'not-a-boolean',
                ],
            ])
            ->assertSessionHasErrors('settings');

        expect(GatewaySettings::where('gateway', 'stripe')->count())->toBe(0);
    }

    public function test_missing_required_keys_keep_an_active_gateway_out_of_checkout(): void
    {
        GatewaySettings::where('gateway', 'stripe')->delete();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.gateways.settings.update', 'stripe'), [
                'active' => '1',
                'settings' => ['publishable_key' => 'pk_live_only'],
            ])
            ->assertRedirect();

        $module = app(ModuleRegistry::class)->getGatewayModule('stripe');
        self::assertNotNull($module);

        $registry = app(ModuleRegistry::class);
        expect($registry->missingGatewaySettings($module, ['active' => '1', 'publishable_key' => 'pk_live_only']))
            ->toBe(['Secret Key'])
            ->and($registry->usableGateways())->not->toContain('stripe');
    }

    public function test_the_report_lists_stripe_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'stripe');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 4], $row['fields']);
    }
}
