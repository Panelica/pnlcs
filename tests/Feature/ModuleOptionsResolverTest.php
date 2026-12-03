<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleOptionSourceInterface;
use App\Services\Module\ModuleOptionsResolver;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class ResolverTestModule implements ModuleOptionSourceInterface
{
    public static int $allowedCalls = 0;

    public static int $forbiddenCalls = 0;

    /** @return list<string> */
    public function optionSources(): array
    {
        return ['listAllowed', 'listNeedsArgument'];
    }

    /** @return array<string, string> */
    public function listAllowed(): array
    {
        self::$allowedCalls++;

        return ['eu' => 'Europe', 'us' => 'United States'];
    }

    /** @return array<string, string> */
    public function deleteAll(): array
    {
        self::$forbiddenCalls++;

        return ['delete' => 'Delete everything'];
    }

    /** @return array<string, string> */
    public function listNeedsArgument(string $argument): array
    {
        self::$forbiddenCalls++;

        return [$argument => $argument];
    }
}

final class ResolverPlainModule
{
    public static int $calls = 0;

    /** @return array<string, string> */
    public function listAnything(): array
    {
        self::$calls++;

        return ['a' => 'A'];
    }
}

final class ModuleOptionsResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        ResolverTestModule::$allowedCalls = 0;
        ResolverTestModule::$forbiddenCalls = 0;
        ResolverPlainModule::$calls = 0;
    }

    public function test_a_declared_source_is_called_and_the_current_value_is_kept(): void
    {
        $fields = [[
            'name' => 'region',
            'type' => 'select',
            'options' => [],
            'options_source' => 'listAllowed',
        ]];

        $resolved = (new ModuleOptionsResolver)->resolve(
            $fields,
            new ResolverTestModule,
            'product:test',
            ['region' => 'legacy'],
        );

        self::assertSame(1, ResolverTestModule::$allowedCalls);
        self::assertArrayHasKey('eu', $resolved[0]['options']);
        self::assertArrayHasKey('legacy', $resolved[0]['options']);
    }

    public function test_an_undeclared_method_is_never_called(): void
    {
        $fields = [[
            'name' => 'region',
            'type' => 'select',
            'options' => [],
            'options_source' => 'deleteAll',
        ]];

        $resolved = (new ModuleOptionsResolver)->resolve($fields, new ResolverTestModule, 'product:test');

        self::assertSame(0, ResolverTestModule::$forbiddenCalls);
        self::assertSame([], $resolved[0]['options']);
    }

    public function test_a_declared_method_with_required_arguments_is_not_called(): void
    {
        $fields = [[
            'name' => 'region',
            'type' => 'select',
            'options' => [],
            'options_source' => 'listNeedsArgument',
        ]];

        $resolved = (new ModuleOptionsResolver)->resolve($fields, new ResolverTestModule, 'product:test');

        self::assertSame(0, ResolverTestModule::$forbiddenCalls);
        self::assertSame([], $resolved[0]['options']);
    }

    public function test_a_module_without_the_declaration_is_not_called(): void
    {
        $fields = [[
            'name' => 'region',
            'type' => 'select',
            'options' => [],
            'options_source' => 'listAnything',
        ]];

        $resolved = (new ModuleOptionsResolver)->resolve($fields, new ResolverPlainModule, 'product:test');

        self::assertSame(0, ResolverPlainModule::$calls);
        self::assertSame([], $resolved[0]['options']);
    }

    public function test_a_static_select_is_unchanged(): void
    {
        $fields = [[
            'name' => 'region',
            'type' => 'select',
            'options' => ['eu' => 'Europe'],
        ]];

        $resolved = (new ModuleOptionsResolver)->resolve($fields, new ResolverPlainModule, 'product:test');

        self::assertSame(['eu' => 'Europe'], $resolved[0]['options']);
    }
}
