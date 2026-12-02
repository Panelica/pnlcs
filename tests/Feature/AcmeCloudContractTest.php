<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleAdminPanelInterface;
use App\Contracts\ModuleCapabilitiesInterface;
use App\Contracts\ModuleClientAreaInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleLifecycleInterface;
use App\Services\Module\ModuleChecker;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use App\Support\Module\ModuleCredential;
use Tests\Fixtures\AcmeCloud\AcmeCloudModule;
use Tests\TestCase;

final class AcmeCloudContractTest extends TestCase
{
    public function test_the_reference_module_declares_every_platform_contract(): void
    {
        $module = new AcmeCloudModule;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertInstanceOf(ModuleCapabilitiesInterface::class, $module);
        self::assertInstanceOf(ModuleAdminPanelInterface::class, $module);
        self::assertInstanceOf(ModuleClientAreaInterface::class, $module);
        self::assertInstanceOf(ModuleLifecycleInterface::class, $module);

        self::assertSame('acmecloud', $module->getModuleName());
        self::assertSame(['admin_panel', 'service_fields', 'client_area'], $module->capabilities());
    }

    public function test_its_schemas_and_credentials_normalise(): void
    {
        $module = new AcmeCloudModule;
        $schema = app(ModuleConfigSchema::class);

        $server = $schema->normalize($module->configSchema('server'), ConfigScope::Server);
        $product = $schema->normalize($module->configSchema('product'), ConfigScope::Product);

        self::assertSame(['account', 'endpoint', 'timeout', 'verify_tls'], array_column($server, 'name'));
        self::assertSame(['plan', 'limits.quota_bytes'], array_column($product, 'name'));

        $credential = ModuleCredential::normalize($module->credentialRequirement());
        self::assertSame('api_key', $credential['kind']);
        self::assertSame(['api_key'], ModuleCredential::secretKeys($credential));
        self::assertSame(['password'], ModuleCredential::columns($credential));
    }

    public function test_the_checker_accepts_the_reference_module(): void
    {
        $checker = app(ModuleChecker::class);

        self::assertSame([], $checker->checkClass('server', 'acmecloud', AcmeCloudModule::class, [
            'version' => '1.0.0',
            'requires' => ['contracts' => ['config@1', 'panel@1', 'retry@1', 'lifecycle@1']],
        ]));
    }

    public function test_the_checker_refuses_a_class_that_is_not_a_server_module(): void
    {
        $issues = app(ModuleChecker::class)->checkClass('server', 'broken', \stdClass::class);

        self::assertNotSame([], $issues);
        self::assertStringContainsString('does not implement', implode(' ', $issues));
    }

    public function test_the_check_command_passes_on_the_installed_modules(): void
    {
        $this->artisan('module:check')->assertSuccessful();
    }
}
