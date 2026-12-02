<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use Tests\TestCase;

final class AcmeMigrateTestModule implements ModuleConfigProviderInterface, ServerModuleInterface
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
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'text'],
            ['name' => 'limits.quota_bytes', 'label' => 'Quota', 'type' => 'bytes'],
        ];
    }

    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }
}

final class ModuleConfigMigrateCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerServer('acmecloud', AcmeMigrateTestModule::class);
    }

    public function test_it_reports_legacy_values_without_writing_by_default(): void
    {
        $product = $this->product(['plan' => 'legacy', 'limits' => ['quota_bytes' => 4096]]);

        $this->artisan('module:migrate-config', ['module' => 'acmecloud'])
            ->expectsOutputToContain('pass --apply to write')
            ->assertSuccessful();

        $config = $product->fresh()->config_options;
        self::assertArrayNotHasKey('modules', $config);
    }

    public function test_it_writes_the_namespaced_values_when_applying(): void
    {
        $product = $this->product(['plan' => 'legacy', 'limits' => ['quota_bytes' => 4096]]);

        $this->artisan('module:migrate-config', ['module' => 'acmecloud', '--apply' => true])
            ->assertSuccessful();

        $config = $product->fresh()->config_options;
        self::assertSame('legacy', $config['modules']['acmecloud']['plan']);
        self::assertSame(4096, $config['modules']['acmecloud']['limits']['quota_bytes']);
    }

    public function test_it_refuses_a_module_without_a_product_schema(): void
    {
        $this->artisan('module:migrate-config', ['module' => 'missing'])
            ->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function product(array $config): Product
    {
        $group = ProductGroup::factory()->create();

        return Product::factory()->create([
            'group_id' => $group->id,
            'server_type' => 'acmecloud',
            'config_options' => $config,
        ]);
    }
}
