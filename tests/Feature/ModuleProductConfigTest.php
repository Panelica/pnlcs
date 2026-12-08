<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleOptionSourceInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleConfigService;
use App\Services\Module\ModuleRegistry;
use Tests\TestCase;

final class AcmeProductTestModule implements ModuleConfigProviderInterface, ModuleOptionSourceInterface, ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => 'ok'];
    }

    public function usageUpdate(Server $server): array
    {
        return ['updated' => 0, 'errors' => 0];
    }

    public function testConnection(Server $server): bool
    {
        return true;
    }

    public function getConfigFields(): array
    {
        return [];
    }

    public function getModuleName(): string
    {
        return 'acmecloud';
    }

    public function configSchema(string $scope): array
    {
        if ($scope !== 'product') {
            return [];
        }

        return [
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'text', 'required' => true],
            ['name' => 'limits.quota_bytes', 'label' => 'Quota', 'type' => 'bytes', 'required' => true],
            ['name' => 'region', 'label' => 'Region', 'type' => 'select', 'options_source' => 'listRegions'],
        ];
    }

    /** @return array<string, string> */
    public function listRegions(): array
    {
        return ['eu' => 'Europe', 'us' => 'United States'];
    }

    /** @return list<string> */
    public function optionSources(): array
    {
        return ['listRegions'];
    }

    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }
}

final class ModuleProductConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerServer('acmecloud', AcmeProductTestModule::class);
    }

    public function test_it_stores_declared_product_fields_in_the_module_namespace(): void
    {
        $group = ProductGroup::factory()->create();

        $this->actingAs($this->admin())
            ->post(route('admin.products.store'), $this->payload($group, [
                'plan' => 'gold',
                'limits.quota_bytes' => '2147483648',
            ]))
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('name', 'Acme Product')->firstOrFail();
        $config = is_string($product->config_options)
            ? json_decode($product->config_options, true)
            : $product->config_options;

        self::assertSame('gold', $config['modules']['acmecloud']['plan']);
        self::assertSame(2147483648, $config['modules']['acmecloud']['limits']['quota_bytes']);
        self::assertArrayNotHasKey('plan', $config);
        self::assertArrayNotHasKey('limits', $config);
    }

    public function test_it_validates_required_product_fields(): void
    {
        $group = ProductGroup::factory()->create();

        $this->actingAs($this->admin())
            ->post(route('admin.products.store'), $this->payload($group, ['plan' => 'gold']))
            ->assertSessionHasErrors('module_config');

        self::assertSame(0, Product::query()->where('name', 'Acme Product')->count());
    }

    public function test_it_updates_the_namespaced_values(): void
    {
        $group = ProductGroup::factory()->create();
        $product = Product::factory()->create([
            'group_id' => $group->id,
            'server_type' => 'acmecloud',
            'config_options' => ['modules' => ['acmecloud' => ['plan' => 'gold', 'limits' => ['quota_bytes' => 100]]]],
        ]);

        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->payload($group, [
                'plan' => 'silver',
                'limits.quota_bytes' => '2048',
            ], $product))
            ->assertSessionHasNoErrors();

        $config = $product->fresh()->config_options;
        self::assertSame('silver', $config['modules']['acmecloud']['plan']);
        self::assertSame(2048, $config['modules']['acmecloud']['limits']['quota_bytes']);
    }

    public function test_it_reads_legacy_flat_values_before_the_first_save(): void
    {
        $group = ProductGroup::factory()->create();
        $product = Product::factory()->create([
            'group_id' => $group->id,
            'server_type' => 'acmecloud',
            'config_options' => ['plan' => 'legacy', 'limits' => ['quota_bytes' => 4096]],
        ]);

        // "plan" is omitted from the request; the legacy flat value satisfies
        // the required rule and is carried into the namespace.
        $this->actingAs($this->admin())
            ->put(route('admin.products.update', $product), $this->payload($group, [
                'limits.quota_bytes' => '2048',
            ], $product))
            ->assertSessionHasNoErrors();

        $config = $product->fresh()->config_options;
        self::assertSame('legacy', $config['modules']['acmecloud']['plan']);
        self::assertSame(2048, $config['modules']['acmecloud']['limits']['quota_bytes']);
    }

    public function test_options_source_is_resolved_and_keeps_the_current_value(): void
    {
        $fields = app(ModuleConfigService::class)->productFields('acmecloud', ['region' => 'legacy']);
        $region = collect($fields)->firstWhere('name', 'region');

        self::assertSame('select', $region['type']);
        self::assertArrayHasKey('eu', $region['options']);
        self::assertArrayHasKey('us', $region['options']);
        self::assertArrayHasKey('legacy', $region['options']);
    }

    public function test_options_source_is_rendered_on_the_edit_form(): void
    {
        $group = ProductGroup::factory()->create();
        $product = Product::factory()->create([
            'group_id' => $group->id,
            'server_type' => 'acmecloud',
            'config_options' => ['modules' => ['acmecloud' => [
                'plan' => 'gold',
                'limits' => ['quota_bytes' => 100],
                'region' => 'eu',
            ]]],
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('<option value="eu"', false)
            ->assertSee('<option value="us"', false);
    }

    public function test_a_legacy_flat_value_outside_the_live_options_stays_selected_on_the_edit_form(): void
    {
        // Written before the platform, at the top level, and no longer in the
        // list the module returns. It has to be offered and selected, or the
        // next save silently swaps it for the first option.
        $group = ProductGroup::factory()->create();
        $product = Product::factory()->create([
            'group_id' => $group->id,
            'server_type' => 'acmecloud',
            'config_options' => ['plan' => 'legacy', 'limits' => ['quota_bytes' => 4096], 'region' => 'apac'],
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('<option value="apac" selected', false)
            ->assertSee('<option value="eu"', false)
            ->assertSee('value="4096"', false);
    }

    public function test_the_create_form_shows_the_module_product_fields(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.products.create'))
            ->assertOk()
            ->assertSee('data-product-module-fields="acmecloud"', false)
            ->assertSee('name="module_config[plan]"', false)
            ->assertSee('<option value="eu"', false);
    }

    public function test_a_value_outside_the_dynamic_options_is_rejected(): void
    {
        $group = ProductGroup::factory()->create();

        $this->actingAs($this->admin())
            ->post(route('admin.products.store'), $this->payload($group, [
                'plan' => 'gold',
                'limits.quota_bytes' => '1024',
                'region' => 'mars',
            ]))
            ->assertSessionHasErrors('module_config');

        self::assertSame(0, Product::query()->where('name', 'Acme Product')->count());
    }

    /**
     * @param  array<string, mixed>  $moduleConfig
     * @return array<string, mixed>
     */
    private function payload(ProductGroup $group, array $moduleConfig, ?Product $product = null): array
    {
        return [
            'name' => $product?->name ?? 'Acme Product',
            'group_id' => $group->id,
            'type' => 'hosting',
            'pay_type' => 'free',
            'server_type' => 'acmecloud',
            'module_config' => $moduleConfig,
        ];
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
