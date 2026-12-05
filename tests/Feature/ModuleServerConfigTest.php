<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ServerModuleInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Server;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use App\Support\Module\ModuleCredentialStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A fictional module used to exercise the platform contracts. It is not part of
 * the application; the registry only learns about it inside these tests.
 */
final class AcmeCloudTestModule implements ModuleConfigProviderInterface, ServerModuleInterface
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
        if ($scope !== 'server') {
            return [];
        }

        return [
            ['name' => 'endpoint', 'label' => 'Endpoint', 'type' => 'url', 'required' => true],
            ['name' => 'timeout', 'label' => 'Timeout', 'type' => 'int', 'default' => 15],
            ['name' => 'verify', 'label' => 'Verify TLS', 'type' => 'bool'],
        ];
    }

    public function credentialRequirement(): array
    {
        return [
            'kind' => 'api_key',
            'required' => true,
            'label' => 'AcmeCloud credentials',
            'fields' => [
                ['key' => 'api_key', 'label' => 'API Key', 'column' => 'password'],
                ['key' => 'signing_secret', 'label' => 'Signing secret'],
            ],
        ];
    }
}

final class ModuleServerConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleRegistry::class)->registerServer('acmecloud', AcmeCloudTestModule::class);
    }

    public function test_it_saves_declared_settings_and_encrypted_credentials(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => [
                    'endpoint' => 'https://api.acme.example/v1',
                    'timeout' => '20',
                    'verify' => '1',
                ],
                'credentials' => ['signing_secret' => 'signing-secret-value'],
            ]))
            ->assertSessionHasNoErrors();

        $server = Server::query()->where('type', 'acmecloud')->firstOrFail();

        self::assertSame('api-key-value', $server->password);
        self::assertSame('https://api.acme.example/v1', $server->settings['endpoint']);
        self::assertSame(20, $server->settings['timeout']);
        self::assertTrue($server->settings['verify']);

        self::assertNotSame(
            'api-key-value',
            DB::table('servers')->where('id', $server->id)->value('password'),
        );
        self::assertNotSame(
            'signing-secret-value',
            DB::table('module_credentials')->where('owner_id', $server->id)->value('value'),
        );
        self::assertSame(
            'signing-secret-value',
            app(ModuleCredentialStore::class)->get('server', $server->id, 'acmecloud', 'signing_secret'),
        );

        $page = $this->actingAs($this->admin())->get(route('admin.config.servers'))->getContent();
        self::assertStringNotContainsString('api-key-value', $page);
        self::assertStringNotContainsString('signing-secret-value', $page);
    }

    public function test_deleting_a_server_removes_its_module_credentials(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => ['endpoint' => 'https://api.acme.example/v1'],
                'credentials' => ['signing_secret' => 'signing-secret-value'],
            ]))
            ->assertSessionHasNoErrors();
        $server = Server::query()->where('type', 'acmecloud')->firstOrFail();
        self::assertSame(1, DB::table('module_credentials')->where('owner_type', 'server')->where('owner_id', $server->id)->count());

        $this->actingAs($this->admin())->delete(route('admin.config.servers.destroy', $server))->assertSessionHas('success');

        self::assertSame(0, DB::table('module_credentials')->where('owner_type', 'server')->where('owner_id', $server->id)->count());
    }

    public function test_an_active_server_needs_the_declared_credentials(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'password' => '',
                'credentials' => [],
            ]))
            ->assertSessionHasErrors();

        self::assertSame(0, Server::query()->where('type', 'acmecloud')->count());
    }

    public function test_inactive_servers_can_be_saved_without_credentials(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'active' => '0',
                'password' => '',
                'credentials' => [],
            ]))
            ->assertSessionHasNoErrors();

        self::assertSame(1, Server::query()->where('type', 'acmecloud')->count());
    }

    public function test_settings_are_validated_by_the_declared_schema(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload([
                'settings' => ['timeout' => '20'],
            ]))
            ->assertSessionHasErrors('settings');
    }

    public function test_a_blank_credential_keeps_the_stored_value(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.config.servers.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $server = Server::query()->where('type', 'acmecloud')->firstOrFail();

        $this->actingAs($this->admin())
            ->put(route('admin.config.servers.update', $server), $this->payload([
                'password' => '',
                'credentials' => ['signing_secret' => ''],
            ]))
            ->assertSessionHasNoErrors();

        $server->refresh();
        self::assertSame('api-key-value', $server->password);
        self::assertSame(
            'signing-secret-value',
            app(ModuleCredentialStore::class)->get('server', $server->id, 'acmecloud', 'signing_secret'),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'AcmeCloud',
            'hostname' => 'acme.example',
            'ip_address' => '203.0.113.9',
            'port' => 443,
            'type' => 'acmecloud',
            'active' => '1',
            'password' => 'api-key-value',
            'access_hash' => '',
            'settings' => [
                'endpoint' => 'https://api.acme.example/v1',
                'verify' => '1',
            ],
            'credentials' => ['signing_secret' => 'signing-secret-value'],
        ], $overrides);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
