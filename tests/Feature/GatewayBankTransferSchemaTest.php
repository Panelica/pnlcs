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
use Modules\Gateways\BankTransfer\BankTransferModule;
use Tests\TestCase;

final class GatewayBankTransferSchemaTest extends TestCase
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

    public function test_banktransfer_declares_its_gateway_schema(): void
    {
        $module = new BankTransferModule;

        self::assertInstanceOf(GatewayModuleInterface::class, $module);
        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        $schema = $module->configSchema('gateway');
        self::assertCount(23, $schema);
        self::assertSame('account_name', $schema[0]['name']);
        self::assertSame('notes', $schema[22]['name']);
        self::assertSame('bool', $schema[1]['type']);
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('registrar'));
        self::assertSame([], $module->configSchema('ssl'));
        self::assertSame('none', $module->credentialRequirement()['kind']);

        app(ModuleConfigSchema::class)->normalize($schema, ConfigScope::Gateway);

        $legacy = collect($module->getConfigFields())->keyBy('name');
        $declared = collect($schema)->keyBy('name');
        self::assertSame($legacy->keys()->all(), $declared->keys()->all());
        foreach ($legacy as $name => $field) {
            self::assertSame($field['type'] === 'yesno' ? 'bool' : $field['type'], $declared[$name]['type'], $name);
            self::assertSame($field['label'], $declared[$name]['label'], $name);
            self::assertSame($field['required'] ?? false, $declared[$name]['required'] ?? false, $name);
            self::assertSame($field['default'] ?? null, $declared[$name]['default'] ?? null, $name);
        }
    }

    public function test_the_declared_fields_are_rendered_and_saved(): void
    {
        GatewaySettings::where('gateway', 'banktransfer')->delete();
        $admin = $this->admin();

        $page = $this->actingAs($admin, 'admin')->get(route('admin.config.gateways'))->assertOk()->getContent();
        self::assertStringContainsString('name="settings[account_name]"', $page);
        self::assertStringContainsString('name="settings[bank_active]"', $page);
        self::assertStringContainsString('name="settings[iban]"', $page);
        self::assertStringContainsString('name="settings[notes]"', $page);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.config.gateways.settings.update', 'banktransfer'), [
                'active' => '1',
                'settings' => [
                    'account_name' => 'Example Account',
                    'bank_active' => '0',
                    'bank_name' => 'Bank One',
                    'bank_currency' => 'PLN',
                    'iban' => 'PL61109010140000071219812874',
                    'bank2_active' => '1',
                    'bank2_name' => 'Bank Two',
                    'bank2_currency' => 'EUR',
                    'notes' => 'Pay within 3 days',
                ],
            ])->assertRedirect();

        expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'account_name')->value('value'))->toBe('Example Account')
            ->and(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'bank_active')->value('value'))->toBe('0')
            ->and(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'iban')->value('value'))->toBe('PL61109010140000071219812874')
            ->and(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'bank2_active')->value('value'))->toBe('1')
            ->and(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'notes')->value('value'))->toBe('Pay within 3 days');
    }

    public function test_the_report_lists_banktransfer_on_the_gateway_contracts(): void
    {
        $row = collect(app(ModulePlatformReport::class)->rows())
            ->firstWhere(fn (array $row) => $row['type'] === 'gateway' && $row['name'] === 'banktransfer');

        self::assertNotNull($row);
        self::assertTrue($row['platform']);
        self::assertSame(['gateway' => 23], $row['fields']);
    }
}
