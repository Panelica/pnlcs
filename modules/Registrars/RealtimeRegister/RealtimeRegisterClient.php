<?php

namespace Modules\Registrars\RealtimeRegister;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Realtime Register REST API v2 client.
 *
 * Written against the official API documentation (dm.realtimeregister.com/docs/api):
 *
 *  - production: https://api.yoursrs.com/v2
 *  - OT&E test:  https://api.yoursrs-ote.com/v2
 *  - every request carries the account key as
 *        Authorization: ApiKey <key>
 *
 * The API is plain JSON: GET reads, POST changes, DELETE removes. Success is
 * the resource itself (there is no envelope); failures are 4xx/5xx with a JSON
 * body, whose message is surfaced to the operator without echoing the key.
 */
final class RealtimeRegisterClient
{
    private const PRODUCTION = 'https://api.yoursrs.com/v2';

    private const OT_E = 'https://api.yoursrs-ote.com/v2';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $customer,
        private readonly bool $testMode = false,
        private readonly int $timeout = 30,
    ) {
        if (trim($this->apiKey) === '') {
            throw new \RuntimeException('Realtime Register API key is not configured.');
        }

        if (trim($this->customer) === '') {
            throw new \RuntimeException('Realtime Register customer handle is not configured.');
        }
    }

    public function baseUrl(): string
    {
        return $this->testMode ? self::OT_E : self::PRODUCTION;
    }

    /** @return array<string, mixed> */
    public function request(string $method, string $path, array $payload = []): array
    {
        $url = $this->baseUrl().$path;

        $request = Http::timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['Authorization' => 'ApiKey '.$this->apiKey]);

        $response = match (strtoupper($method)) {
            'GET' => $request->get($url),
            'POST' => $request->post($url, $payload),
            'PUT' => $request->put($url, $payload),
            'DELETE' => $request->delete($url, $payload),
            default => throw new \InvalidArgumentException('Unsupported HTTP method: '.$method),
        };

        if (! $response->successful()) {
            throw RealtimeRegisterException::fromResponse($response);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function check(string $domain): array
    {
        return $this->request('GET', '/domains/'.self::domainSegment($domain).'/check');
    }

    public function get(string $domain): array
    {
        return $this->request('GET', '/domains/'.self::domainSegment($domain));
    }

    /** @param array<string, mixed> $payload */
    public function create(string $domain, array $payload): array
    {
        return $this->request('POST', '/domains/'.self::domainSegment($domain), $payload);
    }

    /** @param array<string, mixed> $payload */
    public function update(string $domain, array $payload): array
    {
        return $this->request('POST', '/domains/'.self::domainSegment($domain).'/update', $payload);
    }

    /** @param array<string, mixed> $payload */
    public function renew(string $domain, array $payload): array
    {
        return $this->request('POST', '/domains/'.self::domainSegment($domain).'/renew', $payload);
    }

    /** @param array<string, mixed> $payload */
    public function transfer(string $domain, array $payload): array
    {
        return $this->request('POST', '/domains/'.self::domainSegment($domain).'/transfer', $payload);
    }

    /** @return array<string, mixed> */
    public function findContactByEmail(string $email): ?array
    {
        $offset = 0;

        do {
            $page = $this->request('GET', '/customers/'.self::segment($this->customer).'/contacts', [
                'limit' => 250,
                'offset' => $offset,
            ]);

            $entities = $page['entities'] ?? [];

            foreach ($entities as $contact) {
                if (is_array($contact) && strcasecmp((string) ($contact['email'] ?? ''), $email) === 0) {
                    return $contact;
                }
            }

            $total = (int) ($page['pagination']['total'] ?? count($entities));
            $offset += count($entities);

            if ($entities === [] || $offset >= $total) {
                break;
            }
        } while ($offset < 2500);

        return null;
    }

    /** @param array<string, mixed> $contact */
    public function createContact(string $handle, array $contact): array
    {
        return $this->request(
            'POST',
            '/customers/'.self::segment($this->customer).'/contacts/'.self::segment($handle),
            $contact
        );
    }

    private static function segment(string $value): string
    {
        return rawurlencode(trim($value));
    }

    private static function domainSegment(string $domain): string
    {
        return self::segment(strtolower(trim($domain)));
    }
}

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