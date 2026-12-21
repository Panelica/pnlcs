<?php

namespace Modules\Registrars\RealtimeRegister;

use App\Contracts\ManagesWhoisPrivacy;
use App\Contracts\RegistrarModuleInterface;
use App\Contracts\SyncsDomainData;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use App\Support\RegistrantContact;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Realtime Register domain registrar.
 *
 * Speaks to the official Realtime Register REST API v2 (api.yoursrs.com in
 * production, api.yoursrs-ote.com for OT&E) with the API key in the
 * Authorization: ApiKey header. The client in this folder is the wire layer;
 * this class maps the panel's domain lifecycle onto the API's operations.
 *
 * Realtime Register identifies the account with a customer handle and every
 * domain with a contact handle. Contacts are created once per client and
 * remembered in registrar settings, exactly like Openprovider's handles, so a
 * second domain does not mint a second registrant. Registration is synchronous
 * and returns the new expiry; renewals update the panel's dates from the
 * response (or from the added term when the API returns none).
 */
final class RealtimeRegisterRegistrar implements ManagesWhoisPrivacy, RegistrarModuleInterface, SyncsDomainData
{
    private const REGISTRAR = 'realtimeregister';

    private const CLIENT_HANDLE_SETTING = 'handle_client_';

    private ?RealtimeRegisterClient $client = null;

    protected array $settings = [];

    public function __construct()
    {
        $this->settings = $this->loadSettings();
    }

    public function getModuleName(): string
    {
        return 'Realtime Register';
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'api_key', 'label' => 'Realtime Register API Key', 'type' => 'password', 'required' => true],
            ['name' => 'customer', 'label' => 'Customer Handle', 'type' => 'text', 'required' => true],
            ['name' => 'test_mode', 'label' => 'OT&E / Sandbox Mode', 'type' => 'yesno', 'default' => '1'],
        ];
    }

    public function testConnection(): array
    {
        try {
            $this->client()->request('GET', '/domains?limit=1');

            return [
                'success' => true,
                'message' => 'Connected to Realtime Register ('.($this->testMode() ? 'OT&E' : 'production').').',
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function register(Domain $domain, int $years, array $params = []): array
    {
        try {
            $registrant = $this->contactHandle($domain, $params);

            $payload = [
                'customer' => $this->customer(),
                'registrant' => $registrant,
                // The API counts the registration period in months.
                'period' => max(1, $years) * 12,
                // Renewals are this panel's job, not the registrar's.
                'autoRenew' => false,
            ];

            $nameservers = $this->nameserverList($params['nameservers'] ?? $domain->nameservers);
            if ($nameservers !== []) {
                $payload['ns'] = $nameservers;
            }

            if (array_key_exists('privacy', $params)) {
                $payload['privacyProtect'] = (bool) $params['privacy'];
            }

            // The account's owner is used for every role; the API accepts the
            // same handle for ADMIN, TECH and BILLING.
            $payload['contacts'] = [
                ['role' => 'ADMIN', 'handle' => $registrant],
                ['role' => 'TECH', 'handle' => $registrant],
                ['role' => 'BILLING', 'handle' => $registrant],
            ];

            $data = $this->client()->create($domain->domain, $payload);

            return [
                'success' => true,
                'status' => $this->mapCreateStatus($data['status'] ?? []),
                'message' => 'Domain registered via Realtime Register.',
                'expiry_date' => isset($data['expiryDate'])
                    ? Carbon::parse((string) $data['expiryDate'])->toDateString()
                    : null,
            ];
        } catch (\Throwable $e) {
            Log::error('Realtime Register register failed for '.$domain->domain.': '.$e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function transfer(Domain $domain, string $eppCode): array
    {
        try {
            $registrant = $this->contactHandle($domain, []);

            $payload = [
                'customer' => $this->customer(),
                'registrant' => $registrant,
                'authcode' => $eppCode,
                'autoRenew' => false,
            ];

            if ($domain->id_protection) {
                $payload['privacyProtect'] = true;
            }

            $data = $this->client()->transfer($domain->domain, $payload);

            $status = strtolower((string) ($data['status'] ?? 'pending'));
            $domainStatus = $status === 'completed' ? 'active' : 'pending_transfer';

            $domain->update([
                'status' => $domainStatus,
                'registrar' => self::REGISTRAR,
            ]);

            return [
                'success' => true,
                'status' => $domainStatus,
                'message' => 'Transfer initiated via Realtime Register.',
            ];
        } catch (\Throwable $e) {
            Log::error('Realtime Register transfer failed for '.$domain->domain.': '.$e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function renew(Domain $domain, int $years): array
    {
        try {
            $payload = [
                'period' => (string) (max(1, $years) * 12),
            ];

            // Sent to avoid a duplicate renewal when the panel retries after a
            // timeout; the API processes the first one and rejects the repeat.
            if ($domain->expiry_date) {
                $payload['expiryDate'] = $domain->expiry_date->toIso8601String();
            }

            $data = $this->client()->renew($domain->domain, $payload);

            $newExpiry = isset($data['expiryDate'])
                ? Carbon::parse((string) $data['expiryDate'])
                : ($domain->expiry_date ?? now())->copy()->addYears(max(1, $years));

            $domain->update([
                'expiry_date' => $newExpiry->toDateString(),
                'next_due_date' => $newExpiry->toDateString(),
            ]);

            return [
                'success' => true,
                'message' => "Domain renewed via Realtime Register for {$years} year(s).",
                'expiry_date' => $newExpiry->toDateString(),
            ];
        } catch (\Throwable $e) {
            Log::error('Realtime Register renew failed for '.$domain->domain.': '.$e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function getNameservers(Domain $domain): array
    {
        try {
            $info = $this->client()->get($domain->domain);

            return $this->nameserverList($info['ns'] ?? []);
        } catch (\Throwable $e) {
            Log::warning('Realtime Register getNameservers failed for '.$domain->domain.': '.$e->getMessage());

            return json_decode($domain->nameservers ?? '[]', true) ?: [];
        }
    }

    public function saveNameservers(Domain $domain, array $nameservers): bool
    {
        try {
            $nameservers = $this->nameserverList($nameservers);

            $this->client()->update($domain->domain, ['ns' => $nameservers]);

            $domain->update(['nameservers' => json_encode($nameservers)]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Realtime Register saveNameservers failed for '.$domain->domain.': '.$e->getMessage());

            return false;
        }
    }

    public function getEPPCode(Domain $domain): string
    {
        try {
            $info = $this->client()->get($domain->domain);

            return (string) ($info['authcode'] ?? '(unavailable)');
        } catch (\Throwable $e) {
            Log::warning('Realtime Register getEPPCode failed for '.$domain->domain.': '.$e->getMessage());

            return '(unavailable)';
        }
    }

    public function getLockStatus(Domain $domain): bool
    {
        try {
            return $this->isLocked($this->client()->get($domain->domain));
        } catch (\Throwable $e) {
            Log::warning('Realtime Register getLockStatus failed for '.$domain->domain.': '.$e->getMessage());

            return false;
        }
    }

    public function toggleLock(Domain $domain, bool $lock): bool
    {
        try {
            $info = $this->client()->get($domain->domain);
            $statuses = $this->statusList($info);

            if ($lock) {
                if (! in_array('CLIENT_TRANSFER_PROHIBITED', $statuses, true)) {
                    $statuses[] = 'CLIENT_TRANSFER_PROHIBITED';
                }
            } else {
                // REGISTRAR_* statuses need a registry/gateway permission this
                // module does not assume; refuse rather than send an update the
                // registry would reject.
                if (in_array('REGISTRAR_TRANSFER_PROHIBITED', $statuses, true)) {
                    Log::warning('Realtime Register cannot remove a registrar transfer lock for '.$domain->domain);

                    return false;
                }

                $statuses = array_values(array_filter(
                    $statuses,
                    fn (string $status): bool => $status !== 'CLIENT_TRANSFER_PROHIBITED'
                ));
            }

            $this->client()->update($domain->domain, ['status' => array_values($statuses)]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Realtime Register toggleLock failed for '.$domain->domain.': '.$e->getMessage());

            return false;
        }
    }

    public function setPrivacy(Domain $domain, bool $enabled): array
    {
        try {
            $this->client()->update($domain->domain, ['privacyProtect' => $enabled]);

            return ['success' => true, 'message' => ''];
        } catch (\Throwable $e) {
            Log::error('Realtime Register setPrivacy failed for '.$domain->domain.': '.$e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function checkAvailability(string $domain): array
    {
        try {
            $data = $this->client()->check($domain);

            return [
                'available' => (bool) ($data['available'] ?? false),
                'domain' => $domain,
                'method' => 'realtimeregister',
                'reason' => $data['reason'] ?? null,
            ];
        } catch (\Throwable $e) {
            Log::warning('Realtime Register checkAvailability failed for '.$domain.': '.$e->getMessage());

            return [
                'available' => false,
                'domain' => $domain,
                'method' => 'realtimeregister',
                'error' => $e->getMessage(),
            ];
        }
    }

    public function syncDomain(Domain $domain): array
    {
        try {
            $info = $this->client()->get($domain->domain);

            return [
                'success' => true,
                'registration_date' => $this->parseDate($info['createdDate'] ?? null),
                'expiry_date' => $this->parseDate($info['expiryDate'] ?? null),
                'status' => $this->mapStatus($this->statusList($info)),
                'locked' => $this->isLocked($info),
                'nameservers' => $this->nameserverList($info['ns'] ?? []),
                'id_protection' => (bool) ($info['privacyProtect'] ?? false),
                'registrar_contact_id' => isset($info['registrant']) ? (string) $info['registrant'] : null,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ── Realtime Register plumbing ───────────────────────────────────────

    private function client(): RealtimeRegisterClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        return $this->client = new RealtimeRegisterClient(
            (string) ($this->settings['api_key'] ?? ''),
            (string) ($this->settings['customer'] ?? ''),
            $this->testMode(),
        );
    }

    private function testMode(): bool
    {
        return ($this->settings['test_mode'] ?? '1') === '1';
    }

    private function customer(): string
    {
        $customer = trim((string) ($this->settings['customer'] ?? ''));

        if ($customer === '') {
            throw new \RuntimeException('Realtime Register customer handle is not configured.');
        }

        return $customer;
    }

    /**
     * The registrant handle for this client, created on first need.
     *
     * Realtime Register's contacts are account-scoped, so a second domain for
     * the same customer reuses the handle. An existing contact with the
     * client's email is reused before a new one is created; the handle is then
     * remembered so the lookup does not repeat.
     */
    private function contactHandle(Domain $domain, array $params): string
    {
        $client = $domain->client;

        if (! $client) {
            throw new \RuntimeException('Domain has no client — cannot create the Realtime Register contact.');
        }

        $stored = RegistrarSettings::where('registrar', self::REGISTRAR)
            ->where('setting', self::CLIENT_HANDLE_SETTING.$client->id)
            ->value('value');

        if ($stored) {
            return $stored;
        }

        $contact = [
            'firstname' => $params['firstname'] ?? $client->first_name,
            'lastname' => $params['lastname'] ?? $client->last_name,
            'email' => $params['email'] ?? $client->email,
            'phone' => $params['phone'] ?? $client->phone_number,
            'address' => $params['address'] ?? $client->address1,
            'address2' => $params['address2'] ?? $client->address2,
            'city' => $params['city'] ?? $client->city,
            'state' => $params['state'] ?? $client->state,
            'postcode' => $params['postcode'] ?? $client->postcode,
            'country' => $params['country'] ?? $client->country,
        ];

        $missing = RegistrantContact::missing($contact);
        if ($missing !== []) {
            throw new \RuntimeException(RegistrantContact::message($missing));
        }

        if (trim((string) $contact['postcode']) === '') {
            throw new \RuntimeException('The registrant details are incomplete (missing: postcode). Complete the client\'s profile and register the domain again.');
        }

        $country = strtoupper((string) $contact['country']);
        if (! preg_match('/^[A-Z]{2}$/', $country)) {
            throw new \RuntimeException('The registrant country must be an ISO 3166-1 alpha2 code.');
        }

        $existing = $this->client()->findContactByEmail((string) $contact['email']);
        if ($existing !== null && isset($existing['handle'])) {
            $handle = (string) $existing['handle'];
            $this->storeHandle($client->id, $handle);

            return $handle;
        }

        $handle = 'cl'.$client->id;

        $payload = [
            'name' => trim((string) $contact['firstname'].' '.($contact['lastname'] ?? '')),
            'addressLine' => array_values(array_filter(
                [$contact['address'], $contact['address2'] ?? null],
                fn ($line): bool => trim((string) $line) !== ''
            )),
            'postalCode' => $contact['postcode'],
            'city' => $contact['city'],
            'country' => $country,
            'email' => $contact['email'],
            'voice' => $this->e164a((string) $contact['phone']),
        ];

        if (trim((string) ($contact['state'] ?? '')) !== '') {
            $payload['state'] = $contact['state'];
        }

        if (filled($client->company_name)) {
            $payload['organization'] = $client->company_name;
        }

        try {
            $created = $this->client()->createContact($handle, $payload);
        } catch (RealtimeRegisterException $e) {
            if ($e->status !== 400) {
                throw $e;
            }

            // The handle may already exist (for example a contact created in
            // the panel or the registrar's portal). Reuse the contact with the
            // same email instead of failing the registration.
            $existing = $this->client()->findContactByEmail((string) $contact['email']);
            if ($existing === null || ! isset($existing['handle'])) {
                throw $e;
            }

            $handle = (string) $existing['handle'];
        }

        if (empty($created['handle'])) {
            throw new \RuntimeException('Realtime Register did not return a contact handle.');
        }

        $this->storeHandle($client->id, (string) $created['handle']);

        return (string) $created['handle'];
    }

    private function storeHandle(int $clientId, string $handle): void
    {
        RegistrarSettings::updateOrCreate(
            ['registrar' => self::REGISTRAR, 'setting' => self::CLIENT_HANDLE_SETTING.$clientId],
            ['value' => $handle]
        );
    }

    /**
     * Realtime Register wants E.164 with a dot after the country code
     * (+31.612345678). Accept +international and 00-international, and refuse
     * a local number instead of guessing a country code.
     */
    private function e164a(string $phone): string
    {
        $digits = preg_replace('/[^\d+]/', '', $phone) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = '+'.substr($digits, 2);
        }

        if (! str_starts_with($digits, '+')) {
            throw new \RuntimeException('The registrant phone number must include a country code (for example +31.612345678).');
        }

        $digits = ltrim($digits, '+');

        if (! preg_match('/^(\d{1,3})(\d{4,})$/', $digits, $matches)) {
            throw new \RuntimeException('The registrant phone number is not a valid E.164 number.');
        }

        return '+'.$matches[1].'.'.$matches[2];
    }

    /** @return array<int, string> */
    private function nameserverList(mixed $nameservers): array
    {
        if (is_string($nameservers)) {
            $nameservers = json_decode($nameservers, true) ?: [];
        }

        $list = [];

        foreach (array_values(array_filter((array) $nameservers)) as $server) {
            $name = is_array($server) ? (string) ($server['name'] ?? '') : (string) $server;
            $name = strtolower(trim($name));

            if ($name !== '') {
                $list[] = $name;
            }
        }

        return $list;
    }

    /** @return list<string> */
    private function statusList(array $info): array
    {
        $status = $info['status'] ?? [];

        if (is_string($status)) {
            return [strtoupper($status)];
        }

        return array_map(
            fn (string $status): string => strtoupper($status),
            array_map('strval', (array) $status)
        );
    }

    private function isLocked(array $info): bool
    {
        $statuses = $this->statusList($info);

        return in_array('CLIENT_TRANSFER_PROHIBITED', $statuses, true)
            || in_array('REGISTRAR_TRANSFER_PROHIBITED', $statuses, true);
    }

    /** @param list<string> $statuses */
    private function mapStatus(array $statuses): string
    {
        if (in_array('EXPIRED', $statuses, true)) {
            return 'expired';
        }

        if (in_array('PENDING_TRANSFER', $statuses, true)) {
            return 'pending_transfer';
        }

        if (in_array('PENDING_VALIDATION', $statuses, true)) {
            return 'pending';
        }

        if ($statuses === [] || in_array('OK', $statuses, true)) {
            return 'active';
        }

        return 'pending';
    }

    /** @param mixed $status */
    private function mapCreateStatus(mixed $status): string
    {
        $statuses = $this->statusList(['status' => (array) $status]);

        if (in_array('PENDING_VALIDATION', $statuses, true)) {
            return 'pending';
        }

        return $statuses === [] || in_array('OK', $statuses, true) ? 'active' : 'pending';
    }

    private function parseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, string> */
    private function loadSettings(): array
    {
        try {
            return RegistrarSettings::where('registrar', self::REGISTRAR)
                ->pluck('value', 'setting')
                ->toArray();
        } catch (\Throwable) {
            return [];
        }
    }
}