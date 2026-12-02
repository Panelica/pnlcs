<?php

declare(strict_types=1);

namespace Tests\Unit\Module;

use App\Support\Module\ModuleCredential;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ModuleCredentialTest extends TestCase
{
    public function test_it_normalises_a_key_mapped_to_an_encrypted_column(): void
    {
        $descriptor = ModuleCredential::normalize([
            'kind' => 'api_key',
            'required' => true,
            'label' => 'API Key',
            'fields' => [
                ['key' => 'api_key', 'label' => 'API Key', 'column' => 'password'],
            ],
        ]);

        self::assertSame('api_key', $descriptor['kind']);
        self::assertTrue($descriptor['required']);
        self::assertSame('API Key', $descriptor['label']);
        self::assertSame('password', $descriptor['fields'][0]['column']);
        self::assertFalse($descriptor['fields'][0]['store']);
        self::assertSame(['password'], ModuleCredential::columns($descriptor));
        self::assertSame(['api_key'], ModuleCredential::secretKeys($descriptor));
    }

    public function test_a_field_without_a_column_uses_the_encrypted_store(): void
    {
        $descriptor = ModuleCredential::normalize([
            'kind' => 'username_password',
            'fields' => [
                ['key' => 'username', 'column' => 'username'],
                ['key' => 'secret'],
            ],
        ]);

        self::assertNull($descriptor['fields'][1]['column']);
        self::assertTrue($descriptor['fields'][1]['store']);
        self::assertSame(['username'], ModuleCredential::columns($descriptor));
    }

    public function test_none_kind_is_never_required(): void
    {
        $descriptor = ModuleCredential::normalize(['kind' => 'none', 'required' => true]);

        self::assertSame('none', $descriptor['kind']);
        self::assertFalse($descriptor['required']);
        self::assertSame([], $descriptor['fields']);
    }

    public function test_required_credentials_need_at_least_one_field(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ModuleCredential::normalize(['kind' => 'api_key', 'required' => true, 'fields' => []]);
    }

    public function test_it_rejects_unknown_kinds(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ModuleCredential::normalize(['kind' => 'telepathy']);
    }

    public function test_it_rejects_duplicate_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ModuleCredential::normalize([
            'kind' => 'custom',
            'fields' => [['key' => 'token'], ['key' => 'token']],
        ]);
    }

    public function test_it_accepts_a_list_of_keys(): void
    {
        $descriptor = ModuleCredential::normalize([
            'kind' => 'custom',
            'fields' => ['first', 'second'],
        ]);

        self::assertSame(['first', 'second'], ModuleCredential::secretKeys($descriptor));
        self::assertTrue($descriptor['fields'][0]['store']);
    }
}
