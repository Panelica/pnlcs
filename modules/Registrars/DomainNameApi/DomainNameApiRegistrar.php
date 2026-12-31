<?php

namespace Modules\Registrars\DomainNameApi;

use App\Contracts\ChecksAvailabilityInBulk;
use App\Contracts\ManagesChildNameservers;
use App\Contracts\ManagesDnsRecords;
use App\Contracts\ManagesDomainContacts;
use App\Contracts\ManagesWhoisPrivacy;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\RegistrarModuleInterface;
use App\Contracts\RestorableRegistrar;
use App\Contracts\SyncsDomainData;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * DomainNameAPI (Atak Domain) reseller module.
 *
 * Talks to the REST API documented at api.domainresellerapi.com. Auth is a
 * reseller UUID plus an API key, both sent as headers on every call — there is
 * no session to keep. The OTE host mirrors production and takes the separate
 * test key, so test_mode swaps the host and nothing else.
 *
 * Availability comes from the registry rather than WHOIS, which is why this
 * module can answer for .dev and .app: Google Registry runs no port-43 WHOIS
 * server for them, so a whois-based lookup cannot.
 */
class DomainNameApiRegistrar implements ModuleConfigProviderInterface, ChecksAvailabilityInBulk, ManagesChildNameservers, ManagesDnsRecords, ManagesDomainContacts, ManagesWhoisPrivacy, RegistrarModuleInterface, RestorableRegistrar, SyncsDomainData
{
    /** Dialling codes for the countries this reseller actually sells into. */
    private const DIAL_CODES = [
        'TR' => '90',  'DE' => '49',  'GB' => '44',  'US' => '1',   'NL' => '31',
        'FR' => '33',  'AT' => '43',  'BE' => '32',  'CH' => '41',  'IT' => '39',
        'ES' => '34',  'AZ' => '994', 'CY' => '357', 'BG' => '359', 'RO' => '40',
        'RU' => '7',   'UA' => '380', 'SE' => '46',  'DK' => '45',  'NO' => '47',
        'PL' => '48',  'CA' => '1',   'AU' => '61',  'AE' => '971', 'SA' => '966',
    ];

    protected string $apiUrl;

    protected string $resellerId;

    protected string $apiKey;

    /** Why the last details() lookup failed, in the registry's words. */
    protected ?string $lastError = null;

    public function __construct()
    {
        $settings = $this->loadSettings();
        $testMode = ($settings['test_mode'] ?? '0') === '1';

        $this->apiUrl = $testMode
            ? 'https://ote.domainresellerapi.com/api/v1'
            : 'https://api.domainresellerapi.com/api/v1';

        $this->resellerId = $settings['reseller_id'] ?? '';
        $this->apiKey     = $testMode
            ? ($settings['api_key_test'] ?? $settings['api_key'] ?? '')
            : ($settings['api_key'] ?? '');
    }

    public function configSchema(string $scope): array
    {
        if ($scope !== 'registrar') {
            return [];
        }

        return [
            ['name' => 'reseller_id', 'label' => 'Reseller ID (UUID)', 'type' => 'text', 'required' => true],
            // Not required: on the test environment the OTE key alone is enough.
            ['name' => 'api_key', 'label' => 'API Key (live)', 'type' => 'password', 'required' => false],
            ['name' => 'api_key_test', 'label' => 'API Key (OTE / test)', 'type' => 'password', 'required' => false],
            ['name' => 'test_mode', 'label' => 'Test Mode (OTE)', 'type' => 'bool', 'default' => '0'],
            ['name' => 'ns1', 'label' => 'Default Nameserver 1', 'type' => 'text', 'required' => false],
            ['name' => 'ns2', 'label' => 'Default Nameserver 2', 'type' => 'text', 'required' => false],
        ];
    }

    /**
     * The registrar scope stores the secrets encrypted in registrar_settings;
     * there is no separate credential mapping.
     *
     * @return array<string, mixed>
     */
    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }

    public function getModuleName(): string
    {
        return 'DomainNameAPI';
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'reseller_id', 'label' => 'Reseller ID (UUID)', 'type' => 'text', 'required' => true],
            ['name' => 'api_key', 'label' => 'API Key (live)', 'type' => 'password', 'required' => false],
            ['name' => 'api_key_test', 'label' => 'API Key (OTE / test)', 'type' => 'password', 'required' => false],
            ['name' => 'test_mode', 'label' => 'Test Mode (OTE)', 'type' => 'yesno', 'default' => '0'],
            ['name' => 'ns1', 'label' => 'Default Nameserver 1', 'type' => 'text', 'required' => false],
            ['name' => 'ns2', 'label' => 'Default Nameserver 2', 'type' => 'text', 'required' => false],
        ];
    }

    // ---------------------------------------------------------------- lookups

    public function checkAvailability(string $domain): array
    {
        // domains/search, not a one-name bulk-search: measured against the
        // live API on 2026-10-01 it answers in about 0.7s where bulk-search
        // takes about 3s for the same single name.
        $response = $this->call('POST', 'domains/search', ['domainName' => $domain]);

        // A transport failure has no info at all and must not be reported as
        // "taken".
        $info = $response['info'] ?? null;
        if (! is_array($info)) {
            return [
                'available' => false,
                'domain'    => $domain,
                'method'    => 'domainnameapi',
                'error'     => $response['_error'] ?? 'No answer from DomainNameAPI.',
            ];
        }

        $available = $this->availabilityOf($info);
        if ($available === null) {
            return [
                'available' => false,
                'domain'    => $domain,
                'method'    => 'domainnameapi',
                'error'     => (string) ($info['reason'] ?? '') ?: 'DomainNameAPI could not check this name.',
            ];
        }

        return [
            'available'  => $available,
            'domain'     => $domain,
            'method'     => 'domainnameapi',
            'price'      => $info['price'] ?? null,
            'currency'   => $info['currency'] ?? null,
            'premium'    => (bool) ($info['isPremium'] ?? false),
            'needs_docs' => (bool) ($info['isDocumentRequired'] ?? false),
            'reason'     => $info['reason'] ?? null,
        ];
    }

    public function checkAvailabilityBulk(array $domains): array
    {
        $domains = array_values(array_unique(array_map('strtolower', $domains)));
        if ($domains === []) {
            return [];
        }

        $response = $this->call('POST', 'domains/bulk-search', array_map(
            fn (string $domain) => ['domainName' => $domain],
            $domains,
        ));

        // The registry answers per domain. A name missing from the answer is
        // left out, not reported as taken: the caller asks WHOIS about it.
        $answers = [];
        foreach ($response['infos'] ?? [] as $info) {
            if (! is_array($info)) {
                continue;
            }
            $name = strtolower((string) ($info['domainName'] ?? ''));
            $available = $this->availabilityOf($info);
            if ($available !== null && in_array($name, $domains, true)) {
                $answers[$name] = ['available' => $available];
            }
        }

        return $answers;
    }

    /**
     * What one search answer says: free, taken, or nothing at all.
     *
     * The registry was asked about the name only when the status is AVAILABLE
     * or NOTAVAILABLE. ERROR is no answer, and NOTAVAILABLE with the reason
     * "Unauthorized TLD" means this reseller account may not sell the ending -
     * the name itself was never looked up. Both used to be read as "taken",
     * so a free .io or .co name showed as registered (DomainNameAPI OTE,
     * 2026-10-01). They are now unanswered, like a failed call: the caller
     * falls back to WHOIS and never reads them as available.
     */
    private function availabilityOf(array $info): ?bool
    {
        $status = strtoupper((string) ($info['status'] ?? ''));
        $reason = (string) ($info['reason'] ?? '');

        if ($status === 'AVAILABLE') {
            return true;
        }

        if ($status === 'NOTAVAILABLE' && stripos($reason, 'unauthorized') === false) {
            return false;
        }

        if (stripos($reason, 'unauthorized') !== false) {
            Log::warning('DomainNameAPI: this reseller account may not sell the ending', [
                'domain' => $info['domainName'] ?? null,
                'reason' => $reason,
            ]);
        }

        return null;
    }

    public function syncDomain(Domain $domain): array
    {
        $info = $this->details($domain->domain);
        if ($info === null) {
            // The registry's own words: "not found" is how the daily sync learns
            // that a domain shown as active was never registered, and a generic
            // sentence hid it.
            return ['success' => false, 'message' => $this->lastError ?? 'Could not read the domain from DomainNameAPI.'];
        }

        return [
            'success'     => true,
            'expiry_date' => $this->parseDate($info['expirationDate'] ?? $info['expirationDateTime'] ?? null),
            'status'      => $info['status'] ?? null,
            'locked'      => $this->readLock($info),
            'nameservers' => $this->readNameservers($info),
            // DomainNameAPI switches WHOIS privacy on at registration by
            // default, whatever the order asked for; the panel showed it as
            // off because nothing read it back.
            // Read like readLock(): "false" must not count as on, and anything
            // unrecognised counts as the registrar not saying.
            'id_protection' => array_key_exists('privacyProtectionStatus', $info)
                ? filter_var($info['privacyProtectionStatus'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : null,
        ];
    }

    // ----------------------------------------------------------- registration

    public function register(Domain $domain, int $years, array $params = []): array
    {
        $settings = $this->loadSettings();
        $contact  = $this->contactPayload($domain, $params);

        $nameservers = array_values(array_filter([
            $params['ns1'] ?? $settings['ns1'] ?? null,
            $params['ns2'] ?? $settings['ns2'] ?? null,
        ]));

        // The API takes one array of contacts, each tagged with its role -
        // not four separately named fields.
        $contacts = [];
        foreach (['Registrant', 'Administrative', 'Technical', 'Billing'] as $role) {
            $contacts[] = array_merge($contact, ['contactType' => $role]);
        }

        $response = $this->call('POST', 'domains/register-with-contacts', [
            'domainName'        => $domain->domain,
            'period'            => $years,
            'nameServers'       => $nameservers,
            'privacyProtection' => (bool) ($params['privacy'] ?? false),
            'lockStatus'        => true,
            'contacts'          => $contacts,
        ]);

        if (! $this->ok($response)) {
            $error = $this->errorOf($response, 'Registration failed');
            Log::error("DomainNameAPI register failed: {$error}", ['domain' => $domain->domain]);

            return ['success' => false, 'message' => $error];
        }

        $domain->update([
            'status'            => 'active',
            'registrar'         => 'DomainNameAPI',
            'registration_date' => now(),
            'expiry_date'       => now()->addYears($years),
            'next_due_date'     => now()->addYears($years),
        ]);

        return ['success' => true, 'message' => 'Domain registered via DomainNameAPI.'];
    }

    public function renew(Domain $domain, int $years): array
    {
        $response = $this->call('POST', 'domains/renew', [
            'domainName' => $domain->domain,
            'period'     => $years,
        ]);

        if (! $this->ok($response)) {
            return ['success' => false, 'message' => $this->errorOf($response, 'Renewal failed')];
        }

        // The module moves the dates on, as the other registrars do:
        // DomainService::renewDomain() leaves them to it on success. Left
        // alone, a paid renewal kept next_due_date where it was, and the
        // "already paid for this period" guard then never billed the next
        // year - the domain lapsed a year later with nobody told.
        $newExpiry = ($domain->expiry_date ?? now())->copy()->addYears($years);
        $domain->update(['expiry_date' => $newExpiry, 'next_due_date' => $newExpiry->copy()]);

        return ['success' => true, 'message' => 'Domain renewed via DomainNameAPI.', 'expiry_date' => $newExpiry->toDateString()];
    }

    /**
     * Bring a domain back from the redemption period (POST domains/restore,
     * which takes the domain name). The new dates are read back afterwards by
     * syncDomain(), so nothing is guessed here.
     */
    public function restore(Domain $domain): array
    {
        $response = $this->call('POST', 'domains/restore', ['domainName' => $domain->domain]);

        if (! $this->ok($response)) {
            return ['success' => false, 'message' => $this->errorOf($response, 'Restore failed')];
        }

        return ['success' => true, 'message' => 'Domain restored via DomainNameAPI.'];
    }

    public function transfer(Domain $domain, string $eppCode): array
    {
        // A transfer normally carries a year with it; an operator who ordered
        // more than one should get what was paid for rather than a hard 1.
        $period = max(1, (int) ($domain->registration_period ?: 1));

        $response = $this->call('POST', 'domains/transfer', [
            'domainName' => $domain->domain,
            'authCode'   => $eppCode,
            'period'     => $period,
        ]);

        if (! $this->ok($response)) {
            return ['success' => false, 'message' => $this->errorOf($response, 'Transfer failed')];
        }

        $domain->update(['status' => 'pending_transfer', 'registrar' => 'DomainNameAPI']);

        return ['success' => true, 'message' => 'Transfer started at DomainNameAPI.'];
    }

    // ------------------------------------------------------------ nameservers

    public function getNameservers(Domain $domain): array
    {
        $info = $this->details($domain->domain);
        if ($info === null) {
            // Fall back to what we last stored rather than blanking the form.
            return json_decode($domain->nameservers ?? '[]', true) ?: [];
        }

        return $this->readNameservers($info);
    }

    public function saveNameservers(Domain $domain, array $nameservers): bool
    {
        // PUT: the API answers POST here with 405 Method Not Allowed, so every
        // nameserver change was refused. Found and verified against the live
        // API by ENA Hosting.
        $response = $this->call('PUT', 'domains/dns/name-server', [
            'domainName'  => $domain->domain,
            'nameServers' => array_values(array_filter($nameservers)),
        ]);

        return $this->ok($response);
    }

    // ------------------------------------------------------------ epp & locks

    public function getEPPCode(Domain $domain): string
    {
        $info = $this->details($domain->domain);

        return (string) ($info['authCode'] ?? $info['authcode'] ?? '(Not available)');
    }

    public function getLockStatus(Domain $domain): bool
    {
        $info = $this->details($domain->domain);
        if ($info === null) {
            // Assume locked: the safe answer when we cannot read the registry.
            return true;
        }

        return $this->readLock($info) ?? true;
    }

    public function toggleLock(Domain $domain, bool $lock): bool
    {
        $response = $this->call('POST', $lock ? 'domains/lock' : 'domains/unlock', [
            'domainName' => $domain->domain,
        ]);

        return $this->ok($response);
    }

    public function setPrivacy(Domain $domain, bool $enabled): array
    {
        $response = $this->call('POST', 'domains/privacy', [
            'domainName' => $domain->domain,
            'privacyStatus' => $enabled,
        ]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'Privacy could not be changed.')];
    }

    public function getContact(Domain $domain): ?array
    {
        $info = $this->details($domain->domain);
        $contacts = is_array($info['contacts'] ?? null) ? $info['contacts'] : [];
        $registrant = collect($contacts)->first(fn ($c) => strcasecmp((string) ($c['contactType'] ?? ''), 'Registrant') === 0) ?? ($contacts[0] ?? null);
        if (! is_array($registrant)) {
            return null;
        }

        $code = trim((string) ($registrant['phoneCountryCode'] ?? ''));
        $phone = trim((string) ($registrant['phone'] ?? ''));

        return [
            'first_name' => (string) ($registrant['firstName'] ?? ''),
            'last_name' => (string) ($registrant['lastName'] ?? ''),
            'company_name' => (string) ($registrant['companyName'] ?? ''),
            'email' => (string) ($registrant['eMail'] ?? $registrant['email'] ?? ''),
            'phone' => $phone !== '' ? ($code !== '' ? "+{$code} {$phone}" : $phone) : '',
            'address1' => (string) ($registrant['address'] ?? ''),
            'city' => (string) ($registrant['city'] ?? ''),
            'state' => (string) ($registrant['state'] ?? ''),
            'postcode' => (string) ($registrant['postalCode'] ?? ''),
            'country' => strtoupper((string) ($registrant['country'] ?? '')),
        ];
    }

    public function saveContact(Domain $domain, array $contact): array
    {
        // The same shape registration sends, so a contact the registry
        // accepted at registration is accepted here.
        $payload = $this->contactPayload($domain, $contact);
        $payload['companyName'] = $payload['Company'] ?? '';

        $contacts = [];
        foreach (['Registrant', 'Administrative', 'Technical', 'Billing'] as $role) {
            $contacts[] = array_merge($payload, ['contactType' => $role]);
        }

        $response = $this->call('PUT', 'domains/contacts/update', [
            'domainName' => $domain->domain,
            'contacts' => $contacts,
        ]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'The contact could not be updated.')];
    }

    public function getChildNameservers(Domain $domain): ?array
    {
        $info = $this->details($domain->domain);
        if ($info === null) {
            return null;
        }

        return array_values(array_map(fn ($host) => [
            'host' => strtolower((string) ($host['name'] ?? '')),
            'ips' => array_values(array_map(fn ($ip) => (string) ($ip['ipAddress'] ?? ''), (array) ($host['ipAddresses'] ?? []))),
        ], array_filter((array) ($info['hosts'] ?? []), 'is_array')));
    }

    public function saveChildNameserver(Domain $domain, string $host, array $ips, bool $exists): array
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $addresses = array_map(fn ($ip) => [
            'ipAddress' => $ip,
            'ipVersion' => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 'v4' : 'v6',
        ], array_values($ips));

        $response = $exists
            ? $this->call('PUT', 'domains/dns/host', ['domainName' => $domain->domain, 'hostName' => $host, 'newHostName' => $host, 'ipAddresses' => $addresses])
            : $this->call('POST', 'domains/dns/host', ['domainName' => $domain->domain, 'hostName' => $host, 'ipAddresses' => $addresses]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'The nameserver could not be saved.')];
    }

    public function deleteChildNameserver(Domain $domain, string $host): array
    {
        $response = $this->call('DELETE', 'domains/dns/host', ['domainName' => $domain->domain, 'hostName' => strtolower(rtrim(trim($host), '.'))]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'The nameserver could not be deleted.')];
    }

    // --------------------------------------------------------------- dns zone

    /**
     * The types a customer manages here. The gateway stores more (ALIAS, DS,
     * NAPTR, PTR, TLSA); those are listed and left alone. NS is not a zone
     * record on this API: delegation belongs to the nameserver calls.
     */
    private const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'];

    /** When the last zone call went out; the gateway answers a burst with 429. */
    private float $lastZoneCallAt = 0.0;

    public function dnsRecordTypes(): array
    {
        return self::DNS_TYPES;
    }

    public function getDnsRecords(Domain $domain): ?array
    {
        $sets = $this->zoneSets($domain);
        if ($sets === null) {
            return null;
        }

        $records = [];
        foreach ($sets as $set) {
            foreach ($set['contents'] as $content) {
                [$priority, $value] = $this->splitPriority($set['type'], $content);
                $records[] = [
                    'id' => $this->recordId($set['type'], $set['name'], $content),
                    'type' => $set['type'],
                    'name' => $set['name'],
                    'content' => $value,
                    'ttl' => $set['ttl'],
                    'priority' => $priority,
                    'editable' => $set['editable'],
                ];
            }
        }

        return $records;
    }

    /**
     * The gateway keeps one SET per name and type, and a write replaces the
     * whole set: a second POST for the same name and type drops the first
     * value, and a DELETE naming one value removes them all. So every change
     * to one record reads the set and writes it back complete. Behaviour as
     * recorded by the registrar's own client library (domainreseller/php-dna,
     * DNARest.php, "Verified live (2026-08-09)").
     */
    public function createDnsRecord(Domain $domain, string $type, string $name, string $content, int $ttl, ?int $priority = null): array
    {
        $type = strtoupper(trim($type));
        if (! in_array($type, self::DNS_TYPES, true)) {
            return ['success' => false, 'message' => "Record type {$type} cannot be managed here."];
        }

        $sets = $this->zoneSets($domain);
        if ($sets === null) {
            return ['success' => false, 'message' => $this->lastError ?? 'The zone could not be read.'];
        }

        $name = $name === '' ? '@' : strtolower($name);
        $value = $this->joinPriority($type, $content, $priority);
        $set = $this->findSet($sets, $type, $name);

        if ($set !== null && ! $set['editable']) {
            return ['success' => false, 'message' => 'This name holds a disabled record and cannot be changed from here.'];
        }
        foreach ($set['contents'] ?? [] as $existing) {
            if ($this->sameValue($type, $existing, $value)) {
                return ['success' => false, 'message' => 'This record already exists.'];
            }
        }

        return $this->writeSet($domain, $type, $name, [...($set['contents'] ?? []), $value], $ttl);
    }

    public function updateDnsRecord(Domain $domain, string $id, string $content, int $ttl, ?int $priority = null): array
    {
        [$type, $name, $old] = $this->readRecordId($id);
        $found = $this->locate($domain, $type, $name, $old);
        if (isset($found['message'])) {
            return ['success' => false, 'message' => $found['message']];
        }

        $value = $this->joinPriority($type, $content, $priority);
        $contents = [];
        foreach ($found['set']['contents'] as $i => $existing) {
            if ($i !== $found['index'] && $this->sameValue($type, $existing, $value)) {
                return ['success' => false, 'message' => 'This record already exists.'];
            }
            $contents[] = $i === $found['index'] ? $value : $existing;
        }

        return $this->writeSet($domain, $type, $name, $contents, $ttl);
    }

    public function deleteDnsRecord(Domain $domain, string $id): array
    {
        [$type, $name, $old] = $this->readRecordId($id);
        $found = $this->locate($domain, $type, $name, $old);
        if (isset($found['message'])) {
            return ['success' => false, 'message' => $found['message']];
        }

        $remaining = $found['set']['contents'];
        $stored = $remaining[$found['index']];
        unset($remaining[$found['index']]);

        if ($remaining !== []) {
            return $this->writeSet($domain, $type, $name, array_values($remaining), $found['set']['ttl']);
        }

        // The last value: the set itself goes. DELETE wants the full name
        // with its dot, and one current value even though it removes all.
        $this->paceZoneCall();
        $response = $this->call('DELETE', 'domains/zones', [
            'domainName' => $domain->domain,
            'Name' => ($name === '@' ? '' : $name.'.').strtolower($domain->domain).'.',
            'Record' => $stored,
            'RecordType' => $type,
        ]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'The record could not be deleted.')];
    }

    /**
     * zones/apply points the domain at the platform's nameservers when it is
     * anywhere else, and changes nothing when it is already there. The client
     * library calls it after every write; here it is its own action, since a
     * customer saving a record on a domain served elsewhere has not asked for
     * the domain to move.
     */
    public function useRegistrarDns(Domain $domain): array
    {
        $this->paceZoneCall();
        $response = $this->call('POST', 'domains/zones/apply?'.http_build_query(['domainName' => $domain->domain]));
        if (! $this->ok($response)) {
            return ['success' => false, 'message' => $this->errorOf($response, 'The nameservers could not be changed.'), 'nameservers' => []];
        }

        return [
            'success' => true,
            'message' => '',
            'nameservers' => array_values(array_filter(array_map('strval', (array) ($response['currentNameServers'] ?? [])))),
        ];
    }

    /**
     * The zone as the gateway keeps it: one entry per name and type.
     *
     * @return list<array{type: string, name: string, ttl: int, contents: list<string>, editable: bool}>|null
     */
    private function zoneSets(Domain $domain): ?array
    {
        $this->lastError = null;
        $this->paceZoneCall();
        $response = $this->call('GET', 'domains/zones', ['domainName' => $domain->domain]);
        if (isset($response['_error']) || ! array_is_list($response)) {
            $this->lastError = is_string($response['_error'] ?? null) ? $response['_error'] : null;

            return null;
        }

        $apex = strtolower($domain->domain);
        $sets = [];
        foreach ($response as $set) {
            if (! is_array($set)) {
                continue;
            }
            // Names come back whole and dotted: "www.example.com.".
            $name = strtolower(rtrim((string) ($set['name'] ?? ''), '.'));
            $name = $name === $apex || $name === '' ? '@' : (str_ends_with($name, '.'.$apex) ? substr($name, 0, -strlen('.'.$apex)) : $name);
            $type = strtoupper((string) ($set['type'] ?? ''));
            $values = array_filter((array) ($set['records'] ?? []), fn ($r) => is_array($r) && (string) ($r['content'] ?? '') !== '');
            if ($type === '' || $values === []) {
                continue;
            }

            $sets[] = [
                'type' => $type,
                'name' => $name,
                'ttl' => (int) ($set['ttl'] ?? 0),
                'contents' => array_values(array_map(fn ($r) => (string) $r['content'], $values)),
                // A write carries values only, so rewriting a set would switch
                // a disabled value back on. Such a set is shown and not touched.
                'editable' => in_array($type, self::DNS_TYPES, true)
                    && ! array_filter($values, fn ($r) => (bool) ($r['disabled'] ?? false)),
            ];
        }

        return $sets;
    }

    /** @return array{type: string, name: string, ttl: int, contents: list<string>, editable: bool}|null */
    private function findSet(array $sets, string $type, string $name): ?array
    {
        foreach ($sets as $set) {
            if ($set['type'] === $type && $set['name'] === $name) {
                return $set;
            }
        }

        return null;
    }

    /**
     * The set a record id points into and where the value sits in it, read
     * fresh, or a message saying why it cannot be changed.
     *
     * @return array{set: array, index: int}|array{message: string}
     */
    private function locate(Domain $domain, string $type, string $name, string $content): array
    {
        if ($type === '') {
            return ['message' => 'The record was not found.'];
        }

        $sets = $this->zoneSets($domain);
        if ($sets === null) {
            return ['message' => $this->lastError ?? 'The zone could not be read.'];
        }

        $set = $this->findSet($sets, $type, $name);
        $index = $set === null ? false : array_search($content, $set['contents'], true);
        if ($index === false) {
            return ['message' => 'The record was not found. It may have been changed elsewhere.'];
        }
        if (! $set['editable']) {
            return ['message' => 'This record cannot be changed from here.'];
        }

        return ['set' => $set, 'index' => (int) $index];
    }

    /** @param list<string> $contents */
    private function writeSet(Domain $domain, string $type, string $name, array $contents, int $ttl): array
    {
        $this->paceZoneCall();
        // The gateway appends the zone itself, so the name goes relative and
        // the domain itself as an empty string ("@" is refused).
        $response = $this->call('POST', 'domains/zones?'.http_build_query(['domainName' => $domain->domain]), [
            'zoneStruct' => [
                'name' => $name === '@' ? '' : $name,
                'ttl' => max(1, min(86400, $ttl)),
                'type' => $type,
                'contents' => array_values($contents),
            ],
        ]);

        return $this->ok($response)
            ? ['success' => true, 'message' => '']
            : ['success' => false, 'message' => $this->errorOf($response, 'The record could not be saved.')];
    }

    /** MX and SRV carry their priority at the front of the value. */
    private function splitPriority(string $type, string $content): array
    {
        if (in_array($type, ['MX', 'SRV'], true) && preg_match('/^(\d+)\s+(\S.*)$/', $content, $m)) {
            return [(int) $m[1], $m[2]];
        }

        return [null, $content];
    }

    private function joinPriority(string $type, string $content, ?int $priority): string
    {
        $content = trim($content);

        return in_array($type, ['MX', 'SRV'], true) ? ($priority ?? ($type === 'MX' ? 10 : 0)).' '.$content : $content;
    }

    /** The gateway hands TXT back quoted and host targets with a trailing dot. */
    private function sameValue(string $type, string $a, string $b): bool
    {
        $normal = function (string $v) use ($type) {
            $v = trim($v);
            if ($type === 'TXT') {
                return strlen($v) > 1 && $v[0] === '"' && str_ends_with($v, '"') ? substr($v, 1, -1) : $v;
            }

            return strtolower(rtrim($v, '.'));
        };

        return $normal($a) === $normal($b);
    }

    private function recordId(string $type, string $name, string $content): string
    {
        return rtrim(strtr(base64_encode(json_encode([$type, $name, $content], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function readRecordId(string $id): array
    {
        $parts = json_decode((string) base64_decode(strtr($id, '-_', '+/'), true), true);

        return is_array($parts) && count($parts) === 3 && array_is_list($parts) && ! array_filter($parts, fn ($p) => ! is_string($p))
            ? [$parts[0], $parts[1], $parts[2]]
            : ['', '', ''];
    }

    /** Zone calls a second apart: one save is a read and a write. */
    private function paceZoneCall(): void
    {
        $wait = 1.0 - (microtime(true) - $this->lastZoneCallAt);
        if ($this->lastZoneCallAt > 0.0 && $wait > 0) {
            Sleep::usleep((int) ($wait * 1_000_000));
        }
        $this->lastZoneCallAt = microtime(true);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The reseller's balance, for the dashboard and the low-balance warning.
     * Auto-renew silently stops working on an empty balance, so this is worth
     * surfacing rather than discovering through a failed renewal.
     */
    public function getBalance(): array
    {
        $response = $this->call('GET', 'deposit/accounts/me');

        return [
            'success'  => ! isset($response['_error']),
            'try'      => $response['tryBalance'] ?? null,
            'usd'      => $response['usdBalance'] ?? null,
            'group'    => $response['resellerGroupName'] ?? null,
            'name'     => $response['resellerName'] ?? null,
            'message'  => $response['_error'] ?? null,
        ];
    }

    protected function details(string $domain): ?array
    {
        $this->lastError = null;
        $response = $this->call('GET', 'domains/info', ['domainName' => $domain]);
        if (! $this->ok($response)) {
            $reason = $response['_error'] ?? $response['message'] ?? $response['operationMessage'] ?? null;
            $this->lastError = is_string($reason) && $reason !== '' ? $reason : null;

            return null;
        }

        return $response['info'] ?? $response['domain'] ?? $response;
    }

    protected function readNameservers(array $info): array
    {
        $ns = $info['nameServers'] ?? $info['nameservers'] ?? [];

        return is_array($ns) ? array_values(array_filter($ns)) : [];
    }

    protected function readLock(array $info): ?bool
    {
        foreach (['lockStatus', 'locked', 'isLocked'] as $key) {
            if (array_key_exists($key, $info)) {
                return filter_var($info[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return null;
    }

    protected function parseDate($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * One contact in the shape DomainNameAPI validates against.
     *
     * The API names its fields in PascalCase and wants the dialling code apart
     * from the number; sending camelCase keys, as this did, meant every field
     * arrived empty and registration was refused on validation.
     */
    protected function contactPayload(Domain $domain, array $params): array
    {
        $client = $domain->client ?? null;

        // Callers spell these both ways; read either rather than silently
        // falling through to a blank.
        $pick = function (array $keys, $fallback = '') use ($params, $client) {
            foreach ($keys as $key) {
                if (! empty($params[$key])) {
                    return (string) $params[$key];
                }
            }

            return (string) ($fallback ?? '');
        };

        $country = strtoupper($pick(['country'], $client->country ?? 'TR')) ?: 'TR';
        [$dialCode, $number] = $this->splitPhone(
            $pick(['phone', 'phone_number'], $client->phone_number ?? ''),
            $country,
            $pick(['phone_prefix'], $client->phone_prefix ?? '')
        );

        return [
            'FirstName'        => $pick(['firstname', 'first_name'], $client->first_name ?? ''),
            'LastName'         => $pick(['lastname', 'last_name'], $client->last_name ?? ''),
            'Company'          => $pick(['company', 'company_name'], $client->company_name ?? ''),
            'EMail'            => $pick(['email'], $client->email ?? ''),
            'PhoneCountryCode' => $dialCode,
            'Phone'            => $number,
            'Address'          => $pick(['address', 'address1'], $client->address1 ?? ''),
            'City'             => $pick(['city'], $client->city ?? ''),
            'State'            => $pick(['state'], $client->state ?? '') ?: $pick(['city'], $client->city ?? ''),
            'PostalCode'       => $pick(['postcode', 'zip', 'zipcode'], $client->postcode ?? ''),
            'Country'          => $country,
        ];
    }

    /**
     * The dialling code and the rest of the number, kept apart.
     *
     * @return array{0: string, 1: string}
     */
    protected function splitPhone(string $raw, string $country, string $prefix = ''): array
    {
        $raw = trim($raw);

        // Written international: the leading digits are the dialling code.
        if (str_starts_with($raw, '+')) {
            $digits = preg_replace('/\D/', '', $raw);

            foreach ([3, 2, 1] as $length) {
                $candidate = substr($digits, 0, $length);

                if (in_array($candidate, self::DIAL_CODES, true)) {
                    return [$candidate, substr($digits, $length)];
                }
            }

            // Unknown code: two digits is the common case.
            return [substr($digits, 0, 2), substr($digits, 2)];
        }

        $digits = preg_replace('/\D/', '', $raw);

        // The dialling code the customer picked next to the number (clients.
        // phone_prefix) wins over a guess from the billing country: a German
        // address with a Turkish mobile was sent to the registry as +49.
        $picked = preg_replace('/\D/', '', $prefix);
        $code = $picked !== '' ? $picked : (self::DIAL_CODES[$country] ?? '90');

        // A local number written with its trunk zero: drop it.
        if (str_starts_with($digits, '0')) {
            $digits = ltrim($digits, '0');
        }

        return [$code, $digits];
    }

    /**
     * A response is only a success when the API says so. Transport failures are
     * tagged with _error so callers can tell "the registry said no" apart from
     * "we never reached the registry".
     */
    protected function ok(array $response): bool
    {
        if (isset($response['_error'])) {
            return false;
        }

        if (array_key_exists('success', $response)) {
            return (bool) $response['success'];
        }

        return true;
    }

    protected function errorOf(array $response, string $fallback): string
    {
        return (string) ($response['_error']
            ?? $response['operationMessage']
            ?? $response['reason']
            ?? $fallback);
    }

    protected function call(string $method, string $endpoint, array $data = []): array
    {
        if ($this->resellerId === '' || $this->apiKey === '') {
            return ['_error' => 'DomainNameAPI credentials are not configured.'];
        }

        try {
            $request = Http::timeout(30)
                ->withHeaders([
                    'X-API-KEY'  => $this->apiKey,
                    '__reseller' => $this->resellerId,
                    'Accept'     => 'application/json',
                ]);

            $url = "{$this->apiUrl}/{$endpoint}";

            // DELETE takes its arguments in the query string, like GET.
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'DELETE' => $request->delete($data === [] ? $url : $url.'?'.http_build_query($data)),
                default => $request->send($method, $url, ['json' => $data]),
            };

            $body = $response->json();

            // A success with no body (204 No Content) is how the nameserver
            // update answers; it was read as an unreadable response and the
            // change reported as failed.
            if ($body === null && $response->successful()) {
                return ['success' => true];
            }

            if (! is_array($body)) {
                return ['_error' => "Unreadable response from DomainNameAPI (HTTP {$response->status()})."];
            }

            // 404 on domains/info means "not registered here", which callers
            // read from success=false — it is not a transport error.
            if ($response->failed() && ! array_key_exists('success', $body)) {
                // The registry's own words, whichever field it used. A bare
                // status code tells an operator nothing about why a paid-for
                // registration was refused.
                // The error may be a string or a nested object; flatten
                // whatever shape it arrives in into one readable sentence.
                $reason = null;
                foreach (['operationMessage', 'message', 'error', 'detail', 'title'] as $field) {
                    $candidate = $body[$field] ?? null;

                    if (is_string($candidate) && $candidate !== '') {
                        $reason = $candidate;
                        break;
                    }

                    if (is_array($candidate)) {
                        $parts = array_filter([
                            $candidate['message'] ?? null,
                            $candidate['details'] ?? null,
                        ], 'is_string');

                        if ($parts) {
                            $reason = implode(' — ', $parts);
                            break;
                        }
                    }
                }

                if ($reason === null && isset($body['errors']) && is_array($body['errors'])) {
                    $flat = [];
                    array_walk_recursive($body['errors'], function ($v) use (&$flat) {
                        if (is_scalar($v)) {
                            $flat[] = (string) $v;
                        }
                    });
                    $reason = $flat ? implode(' ', array_slice($flat, 0, 4)) : null;
                }

                Log::warning('DomainNameAPI refused a call', [
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                    'body' => mb_substr(json_encode($body, JSON_UNESCAPED_UNICODE), 0, 600),
                ]);

                return ['_error' => $reason !== null
                    ? "DomainNameAPI: {$reason} (HTTP {$response->status()})"
                    : "DomainNameAPI returned HTTP {$response->status()}."];
            }

            return $body;
        } catch (\Throwable $e) {
            Log::error('DomainNameAPI call failed', ['endpoint' => $endpoint, 'message' => $e->getMessage()]);

            return ['_error' => 'Could not reach DomainNameAPI: '.$e->getMessage()];
        }
    }

    protected function loadSettings(): array
    {
        try {
            $rows = RegistrarSettings::where('registrar', 'domainnameapi')->get();
            $settings = [];
            foreach ($rows as $row) {
                $settings[$row->setting] = $row->value;
            }

            return $settings;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
