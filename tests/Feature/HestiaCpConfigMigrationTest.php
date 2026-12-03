<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Services\Module\ModuleRegistry;
use Modules\Servers\HestiaCP\HestiaCPModule;
use Tests\TestCase;

final class HestiaCpConfigMigrationTest extends TestCase
{
    public function test_hestiacp_declares_the_platform_contract_without_extra_fields(): void
    {
        $module = new HestiaCPModule;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame([], $module->configSchema('server'));
        self::assertSame([], $module->configSchema('product'));
        self::assertSame('none', $module->credentialRequirement()['kind']);
        self::assertSame([], $module->getConfigFields());
    }

    public function test_it_keeps_the_legacy_either_credential_rule(): void
    {
        self::assertSame('either', app(ModuleRegistry::class)->serverCredentialRequirement('hestiacp'));
        self::assertSame([], app(ModuleRegistry::class)->serverConfigFields('hestiacp'));
    }
}
