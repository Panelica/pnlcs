<?php

namespace Modules\Servers\VpnResellers;

use App\Contracts\ServerModuleInterface;
use App\Models\Service;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class VpnResellersModule implements ServerModuleInterface
{
    public function getModuleName(): string
    {
        return 'vpnresellers';
    }

    /**
     * Campi opzionali se usati da form di configurazione.
     * Per i Server Modules i dati di connessione principali (hostname, password/API token)
     * arrivano dal form Setup -> Servers di PNLCS.
     */
    public function getConfigFields(): array
    {
        return [
            [
                'name'     => 'project_id',
                'label'    => 'Project ID (opzionale)',
                'type'     => 'text',
                'required' => false,
            ],
        ];
    }

    /**
     * Verifica la connessione e la validità del token Bearer.
     */
    public function testConnection($server): array
    {
        try {
            $response = $this->client($server)->get($this->baseUrl($server) . '/accounts', [
                'per_page' => 1,
            ]);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => "VPNresellers HTTP {$response->status()}: " . mb_substr($response->body(), 0, 200),
                ];
            }

            return [
                'success' => true,
                'message' => 'Connessione a VPNresellers API riuscita.',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Errore connessione VPNresellers: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Attiva un nuovo account VPN su VPNresellers.
     */
    public function create(Service $service): array
    {
        try {
            $server   = $service->server;
            $client   = $service->client;
            $username = $service->username ?: 'vpn_' . $service->id . '_' . Str::lower(Str::random(4));
            $password = $service->password ?: Str::password(18);

            $payload = [
                'username' => $username,
                'password' => $password,
            ];

            if ($client) {
                $payload['customer'] = array_filter([
                    'first_name' => $client->firstname ?? 'Cliente',
                    'last_name'  => $client->lastname ?? ('ID-' . $client->id),
                    'email'      => $client->email ?? null,
                ]);
            }

            $response = $this->client($server)->post($this->baseUrl($server) . '/accounts', $payload);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => "Creazione VPN fallita (HTTP {$response->status()}): " . mb_substr($response->body(), 0, 300),
                ];
            }

            $data      = $response->json('data') ?? [];
            $accountId = $data['id'] ?? null;

            if (! $accountId) {
                return [
                    'success' => false,
                    'message' => 'Risposta VPNresellers priva di data.id.',
                ];
            }

            // Imposta subito la scadenza allineata alla due_date del servizio in PNLCS
            if ($service->next_due_date) {
                $this->client($server)->put($this->baseUrl($server) . "/accounts/{$accountId}/expire", [
                    'expired_at' => $service->next_due_date->format('Y-m-d H:i:s'),
                ]);
            }

            return [
                'success' => true,
                'message' => "Account VPN creato (ID: {$accountId}).",
                'data'    => [
                    'account_id' => $accountId,
                    'username'   => $username,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Errore create VPNresellers: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Rinnovo periodico: chiamato da PNLCS dopo il pagamento della fattura di rinnovo
     * e l'avanzamento di due_date. Idempotente perché imposta direttamente la data target.
     */
    public function renew(Service $service): array
    {
        try {
            $server    = $service->server;
            $accountId = $this->resolveAccountId($service);
            $newExpiry = $service->next_due_date?->format('Y-m-d H:i:s');

            if (! $newExpiry) {
                return [
                    'success' => false,
                    'message' => 'Data di scadenza mancante sul servizio.',
                ];
            }

            $response = $this->client($server)->put(
                $this->baseUrl($server) . "/accounts/{$accountId}/expire",
                ['expired_at' => $newExpiry]
            );

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => "Rinnovo VPN fallito (HTTP {$response->status()}): " . mb_substr($response->body(), 0, 300),
                ];
            }

            return [
                'success' => true,
                'message' => "Scadenza account VPN {$accountId} aggiornata al {$newExpiry}.",
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Errore renew VPNresellers: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Sospende (disabilita) l'account VPN per morosità senza eliminarlo.
     */
    public function suspend(Service $service): array
    {
        try {
            $server    = $service->server;
            $accountId = $this->resolveAccountId($service);

            $response = $this->client($server)->put(
                $this->baseUrl($server) . "/accounts/{$accountId}/disable"
            );

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => "Sospensione VPN fallita (HTTP {$response->status()}): " . mb_substr($response->body(), 0, 300),
                ];
            }

            return [
                'success' => true,
                'message' => "Account VPN {$accountId} sospeso.",
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Errore suspend VPNresellers: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Riattiva l'account riallineando la scadenza futura.
     */
    public function unsuspend(Service $service): array
    {
        return $this->renew($service);
    }

    /**
     * Termina il servizio disabilitando l'account lato VPNresellers.
     */
    public function terminate(Service $service): array
    {
        return $this->suspend($service);
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return [
            'success' => false,
            'message' => 'Cambio password non ancora mappato su questo modulo.',
        ];
    }

    public function changePackage(Service $service): array
    {
        return [
            'success' => true,
            'message' => 'Nessun cambio pacchetto lato API VPNresellers richiesto.',
        ];
    }

    public function usageUpdate($server): array
    {
        return [
            'success' => true,
            'message' => 'Aggiornamento usage non richiesto per VPNresellers.',
        ];
    }

    private function baseUrl($server): string
    {
        $host = trim((string) ($server->hostname ?? ''));

        if ($host === '') {
            return 'https://api.vpnresellers.com/v4_1';
        }

        if (! str_starts_with($host, 'http://') && ! str_starts_with($host, 'https://')) {
            $host = 'https://' . $host;
        }

        return rtrim($host, '/');
    }

    private function client($server): PendingRequest
    {
        // Il token Bearer va inserito nel campo Password o Access Hash di Setup -> Servers
        $token = (string) ($server->access_hash ?: $server->password ?? '');

        if ($token === '') {
            throw new RuntimeException('Token API VPNresellers mancante nella configurazione del server.');
        }

        return Http::withToken($token)
            ->acceptJson()
            ->timeout(30);
    }

    private function resolveAccountId(Service $service): string
    {
        // Verifica il nome esatto della colonna in cui PNLCS salva l'ID esterno del servizio
        $accountId = (string) ($service->dedicated_ip ?: $service->username ?? '');

        if ($accountId === '') {
            throw new RuntimeException("ID account VPN non trovato per il servizio #{$service->id}.");
        }

        return $accountId;
    }
}
