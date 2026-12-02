<?php

declare(strict_types=1);

namespace App\Support\Module;

/**
 * The result of one module operation.
 *
 * Modules return this instead of an ad-hoc array so the queue can decide
 * whether to retry without guessing from the message. The `retryable` value is
 * tri-state: true, false, or null when the module says nothing and the
 * platform applies its fallback.
 */
final class ModuleResult
{
    /** As long an error code as module_queue.error_code holds. */
    public const MAX_ERROR_CODE = 64;

    /** The longest delay a module may ask for: a day. */
    public const MAX_RETRY_AFTER = 86400;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $diagnostics  Already redacted.
     */
    public function __construct(
        public readonly bool $success,
        public readonly string $message = '',
        public readonly array $data = [],
        public readonly ?bool $retryable = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $errorCode = null,
        public readonly array $diagnostics = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function success(string $message = '', array $data = []): self
    {
        return new self(true, $message, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $diagnostics
     */
    public static function failure(
        string $message,
        array $data = [],
        ?bool $retryable = null,
        ?int $retryAfter = null,
        ?string $errorCode = null,
        array $diagnostics = [],
    ): self {
        return new self(false, $message, $data, $retryable, $retryAfter, $errorCode, $diagnostics);
    }

    /**
     * Accept a legacy result array, where retry information may live at the top
     * level or inside data.
     *
     * @param  array<string, mixed>  $result
     */
    public static function fromArray(array $result): self
    {
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        $retryable = null;
        if (array_key_exists('retryable', $result)) {
            $retryable = (bool) $result['retryable'];
        } elseif (array_key_exists('retryable', $data)) {
            $retryable = (bool) $data['retryable'];
        }

        $retryAfter = $result['retry_after'] ?? $data['retry_after'] ?? null;

        $errorCode = $result['error_code'] ?? $data['error_code'] ?? null;

        $diagnostics = is_array($result['diagnostics'] ?? null) ? $result['diagnostics'] : [];

        return new self(
            (bool) ($result['success'] ?? false),
            (string) ($result['message'] ?? ''),
            $data,
            $retryable,
            is_numeric($retryAfter) ? (int) $retryAfter : null,
            is_string($errorCode) && $errorCode !== '' ? $errorCode : null,
            $diagnostics,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'success' => $this->success,
            'message' => $this->message,
            'data' => $this->data,
        ];

        if ($this->retryable !== null) {
            $result['retryable'] = $this->retryable;
        }
        if ($this->retryAfter !== null) {
            $result['retry_after'] = $this->retryAfter;
        }
        if ($this->errorCode !== null && $this->errorCode !== '') {
            $result['error_code'] = $this->errorCode;
        }
        if ($this->diagnostics !== []) {
            $result['diagnostics'] = $this->diagnostics;
        }

        return $result;
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    /**
     * True only when the module explicitly allowed a retry. A null value is the
     * platform's fallback signal, handled by the queue.
     */
    public function isRetryable(): bool
    {
        return $this->retryable === true;
    }

    /**
     * The delay the module asked for, bounded.
     *
     * A module is third-party code and this value is written straight onto
     * module_queue.next_attempt_at, a timestamp, and read by the scheduler: a
     * negative delay would schedule the retry in the past and defeat the
     * backoff, and a number of seconds past 2038 cannot be stored at all. A
     * negative value is read as "said nothing", so the historical backoff
     * applies; anything longer than a day is capped.
     */
    public function retryAfter(): ?int
    {
        if ($this->retryAfter === null || $this->retryAfter < 0) {
            return null;
        }

        return min($this->retryAfter, self::MAX_RETRY_AFTER);
    }

    /**
     * The module's error code, cut to what the column holds.
     *
     * module_queue.error_code is a 64-character column; an unbounded value
     * from a module would throw on the update that records the failure, and
     * the queue run would stop on a row it was in the middle of reporting.
     */
    public function errorCode(): ?string
    {
        if ($this->errorCode === null) {
            return null;
        }

        return mb_substr($this->errorCode, 0, self::MAX_ERROR_CODE) ?: null;
    }
}
