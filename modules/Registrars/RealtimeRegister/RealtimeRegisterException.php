<?php

namespace Modules\Registrars\RealtimeRegister;

use Illuminate\Http\Client\Response;

/**
 * A Realtime Register API failure: the HTTP status and the provider's JSON
 * body are kept so the operator gets the provider's message, never the API key.
 */
final class RealtimeRegisterException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $responseBody = '',
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $body = $response->json();
        $message = is_array($body) ? self::extractMessage($body) : null;

        if ($message === null) {
            $raw = trim((string) $response->body());
            $message = $raw === '' ? 'HTTP '.$response->status() : substr($raw, 0, 500);
        }

        return new self(
            'Realtime Register API error (HTTP '.$response->status().'): '.$message,
            $response->status(),
            (string) $response->body(),
        );
    }

    /** @param array<string, mixed> $body */
    private static function extractMessage(array $body): ?string
    {
        $candidates = [
            $body['message'] ?? null,
            $body['error']['message'] ?? null,
            $body['error']['description'] ?? null,
            $body['description'] ?? null,
            $body['desc'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        if (isset($body['error']) && is_array($body['error'])) {
            foreach ($body['error'] as $value) {
                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            }
        }

        return null;
    }
}
