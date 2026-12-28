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
use Modules\Gateways\AuthorizeNet\AuthorizeNetModule;
use Tests\TestCase;

final class GatewayAuthorizeSchemaTest extends TestCase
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

    public function test_authorize_declares_its_gateway_schema(): void
    {
        $module = new AuthorizeNetModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(
            ['api_login_id', 'transaction_key', 'client_key', 'sandbox'],
            array_column($module->configSchema('gateway'), 'name')
        );
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame([], $module->configSchema('ssl'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        $fields = app(ModuleConfigSchema::class)->normalize($module->configSchema('gateway'), ConfigScope::Gateway);
        self::assertFalse($fields[0]['secret']);
        self::assertTrue($fields[1]['secret']);
        self::assertFalse($fields[2]['secret']);
        self::assertSame(['0' => 'Live', '1' => 'Sandbox'], $fields[3]['options']);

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
        GatewaySettings::where('gateway', 'authorize')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[api_login_id]"', $page);
        self::assertStringContainsString('name="settings[transaction_key]"', $page);
        self::assertStringContainsString('name="settings[client_key]"', $page);
        self::assertStringContainsString('name="settings[sandbox]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'authorize'), [
                'active' => '1',
                'settings' => [
                    'api_login_id' => 'login_one',
                    'transaction_key' => 'txn_key_one',
                    'client_key' => 'client_one',
                    'sandbox' => '1',
                ],
            ])->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'authorize'), [
                'active' => '1',
                'settings' => [
                    'api_login_id' => 'login_two',
                    'transaction_key' => '',
                    'client_key' => 'client_two',
                    'sandbox' => '0',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'authorize')->where('setting', 'api_login_id')->value('value'))->toBe('login_two')
            ->and(GatewaySettings::where('gateway', 'authorize')->where('setting', 'transaction_key')->value('value'))->toBe('txn_key_one')
            ->and(GatewaySettings::where('gateway', 'authorize')->where('setting', 'client_key')->value('value'))->toBe('client_two')
            ->and(GatewaySettings::where('gateway', 'authorize')->where('setting', 'sandbox')->value('value'))->toBe('0');
    }

    public function test_the_report_lists_authorize_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'authorize');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 4], $row['fields']);
    }
}
