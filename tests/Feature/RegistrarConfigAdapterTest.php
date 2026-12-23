<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleOptionSourceInterface;
use App\Contracts\ModuleValidationInterface;
use App\Contracts\RegistrarModuleInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use App\Services\Module\ModuleRegistry;
use Tests\TestCase;

/**
 * The registrar screen reads a module's declared registrar schema, fills its
 * dynamic selects through the declared option sources, validates and saves it
 * into registrar_settings as before.
 */
final class SchemaRegistrarTestModule implements ModuleConfigProviderInterface, ModuleOptionSourceInterface, ModuleValidationInterface, RegistrarModuleInterface
{
    public function register(Domain $domain, int $years, array $params = []): array
    {
        return ['success' => true];
    }

    public function transfer(Domain $domain, string $eppCode): array
    {
        return ['success' => true];
    }

    public function renew(Domain $domain, int $years): array
    {
        return ['success' => true];
    }

    public function getNameservers(Domain $domain): array
    {
        return [];
    }

    public function saveNameservers(Domain $domain, array $nameservers): bool
    {
        return true;
    }

    public function getEPPCode(Domain $domain): string
    {
        return '';
    }

    public function getLockStatus(Domain $domain): bool
    {
        return true;
    }

    public function toggleLock(Domain $domain, bool $lock): bool
    {
        return true;
    }

    public function checkAvailability(string $domain): array
    {
        return ['available' => true];
    }

    public function getConfigFields(): array
    {
        return [['name' => 'legacy_only', 'label' => 'Legacy only', 'type' => 'text']];
    }

    public function getModuleName(): string
    {
        return 'Schema registrar';
    }

    public function configSchema(string $scope): array
    {
        if ($scope !== 'registrar') {
            return [];
        }

        return [
            ['name' => 'api_key', 'label' => 'API Key', 'type' => 'text', 'required' => true],
            ['name' => 'api_secret', 'label' => 'API Secret', 'type' => 'password', 'required' => true],
            ['name' => 'region', 'label' => 'Region', 'type' => 'select', 'options' => ['eu' => 'Europe', 'us' => 'United States'], 'default' => 'eu'],
            ['name' => 'contact_field', 'label' => 'Contact field', 'type' => 'select', 'options' => ['' => '— Auto —'], 'options_source' => 'contactFields'],
            ['name' => 'margin', 'label' => 'Margin (%)', 'type' => 'text'],
            ['name' => 'sandbox', 'label' => 'Sandbox Mode', 'type' => 'bool', 'default' => '1'],
        ];
    }

    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }

    public function optionSources(): array
    {
        return ['contactFields'];
    }

    public function contactFields(): array
    {
        return ['company' => 'Company', 'vat' => 'VAT'];
    }

    public function validateConfig(string $scope, array $values, array $existing = []): array
    {
        if ($scope === 'registrar' && isset($values['margin']) && $values['margin'] !== '' && (float) $values['margin'] < 0) {
            return ['margin' => 'Margin cannot be negative.'];
        }

        return [];
    }
}

final class RegistrarConfigAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerRegistrar('schemareg', SchemaRegistrarTestModule::class);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }

    public function test_the_screen_renders_the_declared_schema_and_its_option_sources(): void
    {
        $page = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.config.registrars'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('name="settings[api_key]"', $page);
        self::assertStringContainsString('name="settings[api_secret]"', $page);
        self::assertStringContainsString('name="settings[contact_field]"', $page);
        self::assertStringContainsString('name="settings[sandbox]"', $page);
        self::assertStringContainsString('<select name="settings[sandbox]"', $page);
        self::assertStringContainsString('Company', $page);
        self::assertStringContainsString('VAT', $page);
        self::assertStringNotContainsString('legacy_only', $page);
    }

    public function test_it_saves_the_declared_fields_into_registrar_settings(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'visible' => '1',
                'settings' => [
                    'api_key' => 'key-1',
                    'api_secret' => 'secret-1',
                    'region' => 'eu',
                    'contact_field' => 'company',
                    'margin' => '5',
                    'sandbox' => '1',
                ],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('key-1', RegistrarSettings::where('registrar', 'schemareg')->where('setting', 'api_key')->first()->value);
        self::assertSame('secret-1', RegistrarSettings::where('registrar', 'schemareg')->where('setting', 'api_secret')->first()->value);
        self::assertSame('company', RegistrarSettings::where('registrar', 'schemareg')->where('setting', 'contact_field')->first()->value);
    }

    public function test_a_blank_secret_keeps_the_stored_one(): void
    {
        RegistrarSettings::create(['registrar' => 'schemareg', 'setting' => 'api_secret', 'value' => 'secret-1']);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'visible' => '1',
                'settings' => ['api_key' => 'key-1', 'api_secret' => '', 'region' => 'eu', 'margin' => '0'],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('secret-1', RegistrarSettings::where('registrar', 'schemareg')->where('setting', 'api_secret')->first()->value);
    }

    public function test_a_missing_required_field_is_refused_before_anything_is_saved(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'visible' => '1',
                'settings' => ['api_secret' => 'secret-1', 'region' => 'eu'],
            ])
            ->assertSessionHasErrors('settings');

        self::assertSame(0, RegistrarSettings::where('registrar', 'schemareg')->count());
    }

    public function test_switching_off_does_not_ask_for_the_missing_credentials(): void
    {
        RegistrarSettings::create(['registrar' => 'schemareg', 'setting' => 'visible', 'value' => '1']);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'settings' => ['api_key' => '', 'api_secret' => '', 'region' => 'eu', 'margin' => '0'],
            ])
            ->assertSessionHasNoErrors();

        self::assertSame('0', RegistrarSettings::where('registrar', 'schemareg')->where('setting', 'visible')->first()->value);
    }

    public function test_a_wrong_value_is_refused_when_switching_off_too(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'settings' => ['region' => 'not-a-region'],
            ])
            ->assertSessionHasErrors('settings');

        self::assertSame(0, RegistrarSettings::where('registrar', 'schemareg')->count());
    }

    public function test_a_cross_field_rule_is_applied(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.config.registrars.settings.update', 'schemareg'), [
                'visible' => '1',
                'settings' => ['api_key' => 'key-1', 'api_secret' => 'secret-1', 'region' => 'eu', 'margin' => '-5'],
            ])
            ->assertSessionHasErrors('settings');
    }
}
