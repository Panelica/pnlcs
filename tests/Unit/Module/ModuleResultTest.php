<?php

declare(strict_types=1);

namespace Tests\Unit\Module;

use App\Support\Module\ModuleResult;
use PHPUnit\Framework\TestCase;

final class ModuleResultTest extends TestCase
{
    public function test_success_carries_message_and_data(): void
    {
        $result = ModuleResult::success('created', ['id' => 'abc']);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->isRetryable());
        self::assertSame([
            'success' => true,
            'message' => 'created',
            'data' => ['id' => 'abc'],
        ], $result->toArray());
    }

    public function test_failure_carries_retry_policy(): void
    {
        $result = ModuleResult::failure('busy', ['attempt' => 2], true, 120, 'RATE_LIMIT');

        self::assertFalse($result->isSuccess());
        self::assertTrue($result->isRetryable());
        self::assertSame(120, $result->retryAfter());
        self::assertSame('RATE_LIMIT', $result->errorCode());
        self::assertSame([
            'success' => false,
            'message' => 'busy',
            'data' => ['attempt' => 2],
            'retryable' => true,
            'retry_after' => 120,
            'error_code' => 'RATE_LIMIT',
        ], $result->toArray());
    }

    public function test_it_normalises_a_legacy_top_level_result(): void
    {
        $result = ModuleResult::fromArray([
            'success' => false,
            'message' => 'nope',
            'data' => ['x' => 1],
            'retryable' => false,
            'error_code' => 'CONFIG',
        ]);

        self::assertFalse($result->isSuccess());
        self::assertFalse($result->isRetryable());
        self::assertSame('CONFIG', $result->errorCode());
        self::assertSame(['x' => 1], $result->data);
    }

    public function test_it_normalises_retry_information_stored_inside_data(): void
    {
        $result = ModuleResult::fromArray([
            'success' => false,
            'message' => 'nope',
            'data' => ['retryable' => true, 'retry_after' => '30', 'error_code' => 'CONFLICT'],
        ]);

        self::assertTrue($result->isRetryable());
        self::assertSame(30, $result->retryAfter());
        self::assertSame('CONFLICT', $result->errorCode());
    }

    public function test_absent_retry_information_is_null_not_false(): void
    {
        $result = ModuleResult::fromArray(['success' => true]);

        self::assertNull($result->retryable);
        self::assertFalse($result->isRetryable());
        self::assertArrayNotHasKey('retryable', $result->toArray());
    }
}
