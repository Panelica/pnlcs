<?php

namespace App\Support\Addons;

class AddonPayloadSanitizer
{
    private const SENSITIVE_KEYS = [
        'password',
        'token',
        'secret',
        'api_key',
        'authorization',
        'access_key',
        'private_key',
        'credentials',
        'client_secret',
    ];

    public function containsSensitiveKeys(mixed $value): bool
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $this->containsSensitiveKeys($decoded);
            }

            return false;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $child) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                return true;
            }

            if ($this->containsSensitiveKeys($child)) {
                return true;
            }
        }

        return false;
    }

    public function sanitize(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return json_encode($this->sanitize($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            return $this->sanitizeText($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $clean = [];

        foreach ($value as $key => $child) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $clean[$key] = '[redacted]';

                continue;
            }

            $clean[$key] = $this->sanitize($child);
        }

        return $clean;
    }

    public function sanitizeText(string $text): string
    {
        $keys = implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), self::SENSITIVE_KEYS));

        $text = preg_replace('/\b('.$keys.'|api[_-]?key|client[_-]?secret)\b\s*[:=]\s*[^\s,;]+/iu', '$1=[redacted]', $text) ?? $text;
        $text = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/iu', 'Bearer [redacted]', $text) ?? $text;

        return $text;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($key)) ?? '';

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === str_replace('_', '', $sensitive)) {
                return true;
            }
        }

        return false;
    }
}
