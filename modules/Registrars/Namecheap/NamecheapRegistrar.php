<?php

namespace Modules\Registrars\Namecheap;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\RegistrarModuleInterface;
use App\Contracts\SyncsDomainData;
use App\Models\Domain;
use App\Models\RegistrarSettings;
use App\Support\RegistrantContact;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NamecheapRegistrar implements ModuleConfigProviderInterface, RegistrarModuleInterface, SyncsDomainData
{
    protected string $apiUrl;

    protected string $apiUser;

    protected string $apiKey;

    protected string $clientIp;

    public function __construct()
    {
        $settings = $this->loadSettings();
        $testMode = ($settings['test_mode'] ?? '1') === '1';
        $this->apiUrl = $testMode
            ? 'https://api.sandbox.namecheap.com/xml.response'
            : 'https://api.namecheap.com/xml.response';
        $this->apiUser = $settings['api_user'] ?? '';
        $this->apiKey = $settings['api_key'] ?? '';
        $this->clientIp = $settings['client_ip'] ?? request()->ip();
    }

    public function configSchema(string $scope): array
    {
        if ($scope !== 'registrar') {
            return [];
        }

        return [
            ['name' => 'api_user', 'label' => 'API Username', 'type' => 'text', 'required' => true],
            ['name' => 'api_key', 'label' => 'API Key', 'type' => 'password', 'required' => true],
            ['name' => 'client_ip', 'label' => 'Whitelisted IP', 'type' => 'text', 'required' => true],
            ['name' => 'test_mode', 'label' => 'Sandbox Mode', 'type' => 'bool', 'default' => '1'],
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
        return 'Namecheap';
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'api_user', 'label' => 'API Username', 'type' => 'text', 'required' => true],
            ['name' => 'api_key', 'label' => 'API Key', 'type' => 'password', 'required' => true],
            ['name' => 'client_ip', 'label' => 'Whitelisted IP', 'type' => 'text', 'required' => true],
            ['name' => 'test_mode', 'label' => 'Sandbox Mode', 'type' => 'yesno', 'default' => '1'],
        ];
    }

    public function register(Domain $domain, int $years, array $params = []): array
    {
        $missing = RegistrantContact::missing($params);
        if ($missing !== []) {
            return ['success' => false, 'message' => RegistrantContact::message($missing)];
        }

        $parts = $this->splitDomain($domain->domain);

        $response = $this->call('namecheap.domains.create', [
            'DomainName' => $domain->domain,
            'Years' => $years,
            'RegistrantFirstName' => $params['firstname'] ?? '',
            'RegistrantLastName' => $params['lastname'] ?? '',
            'RegistrantAddress1' => $params['address'] ?? '',
            'RegistrantCity' => $params['city'] ?? '',
            'RegistrantStateProvince' => $params['state'] ?? '',
            'RegistrantPostalCode' => $params['postcode'] ?? '',
            'RegistrantCountry' => $params['country'] ?? '',
            'RegistrantPhone' => $params['phone'] ?? '',
            'RegistrantEmailAddress' => $params['email'] ?? '',
            // Tech/Admin/AuxBilling = same as Registrant
            'TechFirstName' => $params['firstname'] ?? '',
            'TechLastName' => $params['lastname'] ?? '',
            'TechAddress1' => $params['address'] ?? '',
            'TechCity' => $params['city'] ?? '',
            'TechStateProvince' => $params['state'] ?? '',
            'TechPostalCode' => $params['postcode'] ?? '',
            'TechCountry' => $params['country'] ?? '',
            'TechPhone' => $params['phone'] ?? '',
            'TechEmailAddress' => $params['email'] ?? '',
            'AdminFirstName' => $params['firstname'] ?? '',
            'AdminLastName' => $params['lastname'] ?? '',
            'AdminAddress1' => $params['address'] ?? '',
            'AdminCity' => $params['city'] ?? '',
            'AdminStateProvince' => $params['state'] ?? '',
            'AdminPostalCode' => $params['postcode'] ?? '',
            'AdminCountry' => $params['country'] ?? '',
            'AdminPhone' => $params['phone'] ?? '',
            'AdminEmailAddress' => $params['email'] ?? '',
            'AuxBillingFirstName' => $params['firstname'] ?? '',
            'AuxBillingLastName' => $params['lastname'] ?? '',
            'AuxBillingAddress1' => $params['address'] ?? '',
            'AuxBillingCity' => $params['city'] ?? '',
            'AuxBillingStateProvince' => $params['state'] ?? '',
            'AuxBillingPostalCode' => $params['postcode'] ?? '',
            'AuxBillingCountry' => $params['country'] ?? '',
            'AuxBillingPhone' => $params['phone'] ?? '',
            'AuxBillingEmailAddress' => $params['email'] ?? '',
            'Nameservers' => implode(',', array_filter([$params['ns1'] ?? '', $params['ns2'] ?? ''])),
        ]);

        if ($response['success']) {
            $domain->update([
                'status' => 'active',
                'registrar' => 'Namecheap',
                'registration_date' => now(),
                'expiry_date' => now()->addYears($years),
                'next_due_date' => now()->addYears($years),
            ]);

            return ['success' => true, 'message' => 'Domain registered via Namecheap.'];
        }

        return ['success' => false, 'message' => $response['error'] ?? 'Registration failed.'];
    }

    public function transfer(Domain $domain, string $eppCode): array
    {
        $response = $this->call('namecheap.domains.transfer.create', [
            'DomainName' => $domain->domain,
            'Years' => 1,
            'EPPCode' => $eppCode,
        ]);

        if ($response['success']) {
            $domain->update(['status' => 'Pending Transfer', 'registrar' => 'Namecheap']);

            return ['success' => true, 'message' => 'Transfer initiated via Namecheap.'];
        }

        return ['success' => false, 'message' => $response['error'] ?? 'Transfer failed.'];
    }

    public function renew(Domain $domain, int $years): array
    {
        $response = $this->call('namecheap.domains.renew', [
            'DomainName' => $domain->domain,
            'Years' => $years,
        ]);

        if ($response['success']) {
            $newExpiry = ($domain->expiry_date ?? now())->addYears($years);
            $domain->update(['expiry_date' => $newExpiry, 'next_due_date' => $newExpiry]);

            return ['success' => true, 'message' => "Domain renewed for {$years} year(s)."];
        }

        return ['success' => false, 'message' => $response['error'] ?? 'Renewal failed.'];
    }

    public function getNameservers(Domain $domain): array
    {
        $response = $this->call('namecheap.domains.dns.getList', [
            'SLD' => $this->splitDomain($domain->domain)['sld'],
            'TLD' => $this->splitDomain($domain->domain)['tld'],
        ]);

        return $response['nameservers'] ?? json_decode($domain->nameservers ?? '[]', true);
    }

    public function saveNameservers(Domain $domain, array $nameservers): bool
    {
        $parts = $this->splitDomain($domain->domain);

        $response = $this->call('namecheap.domains.dns.setCustom', [
            'SLD' => $parts['sld'],
            'TLD' => $parts['tld'],
            'Nameservers' => implode(',', $nameservers),
        ]);

        if ($response['success']) {
            $domain->update(['nameservers' => json_encode($nameservers)]);

            return true;
        }

        return false;
    }

    public function getEPPCode(Domain $domain): string
    {
        // Namecheap doesn't have a direct API for EPP code retrieval
        // It's sent via email when transfer lock is disabled
        return '(Sent to registrant email)';
    }

    public function getLockStatus(Domain $domain): bool
    {
        $response = $this->call('namecheap.domains.getRegistrarLock', [
            'DomainName' => $domain->domain,
        ]);

        return $response['locked'] ?? true;
    }

    public function toggleLock(Domain $domain, bool $lock): bool
    {
        $response = $this->call('namecheap.domains.setRegistrarLock', [
            'DomainName' => $domain->domain,
            'LockAction' => $lock ? 'LOCK' : 'UNLOCK',
        ]);

        return $response['success'] ?? false;
    }

    public function checkAvailability(string $domain): array
    {
        $response = $this->call('namecheap.domains.check', [
            'DomainList' => $domain,
        ]);

        return [
            'available' => $response['available'] ?? false,
            'domain' => $domain,
            'method' => 'namecheap_api',
        ];
    }

    protected function call(string $command, array $params = []): array
    {
        $queryParams = array_merge([
            'ApiUser' => $this->apiUser,
            'ApiKey' => $this->apiKey,
            'UserName' => $this->apiUser,
            'ClientIp' => $this->clientIp,
            'Command' => $command,
        ], $params);

        try {
            $response = Http::timeout(30)->get($this->apiUrl, $queryParams);
        } catch (\Throwable $e) {
            Log::error("Namecheap API error: {$e->getMessage()}");

            return ['success' => false, 'error' => 'Could not connect to Namecheap API'];
        }

        if (! $response->successful()) {
            return ['success' => false, 'error' => "HTTP {$response->status()} from Namecheap API"];
        }

        return $this->parseResponse($response->body(), $command);
    }

    protected function parseResponse(string $xml, string $command): array
    {
        try {
            $doc = simplexml_load_string($xml);
            if ($doc === false) {
                return ['success' => false, 'error' => 'Invalid XML from Namecheap'];
            }

            $status = (string) ($doc['Status'] ?? 'ERROR');

            if ($status === 'ERROR') {
                $errors = $doc->Errors->Error ?? [];
                $errorMsg = '';
                foreach ($errors as $err) {
                    $errorMsg .= (string) $err.' ';
                }

                return ['success' => false, 'error' => trim($errorMsg) ?: 'Unknown Namecheap error'];
            }

            $result = ['success' => true];

            // Parse domain check response
            if (str_contains($command, 'domains.check')) {
                $domainResult = $doc->CommandResponse->DomainCheckResult ?? null;
                if ($domainResult) {
                    $result['available'] = strtolower((string) ($domainResult['Available'] ?? 'false')) === 'true';
                }
            }

            // Parse nameserver list
            if (str_contains($command, 'dns.getList')) {
                $nsList = $doc->CommandResponse->DomainDNSGetListResult->Nameserver ?? [];
                $ns = [];
                foreach ($nsList as $nsItem) {
                    $ns[] = (string) $nsItem;
                }
                $result['nameservers'] = $ns;
            }

            // Parse the domain list (used by syncDomain)
            if (str_contains($command, 'domains.getList')) {
                $domains = [];
                $rows = $doc->CommandResponse->DomainGetListResult->Domain ?? [];
                foreach ($rows as $row) {
                    $name = strtolower((string) ($row['Name'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $domains[$name] = [
                        'expires' => (string) ($row['Expires'] ?? ''),
                        'created' => (string) ($row['Created'] ?? ''),
                        'is_expired' => strtolower((string) ($row['IsExpired'] ?? 'false')) === 'true',
                        'is_locked' => strtolower((string) ($row['IsLocked'] ?? 'false')) === 'true',
                        'auto_renew' => strtolower((string) ($row['AutoRenew'] ?? 'false')) === 'true',
                    ];
                }
                $result['domains'] = $domains;
            }

            // Parse registrar lock
            if (str_contains($command, 'getRegistrarLock')) {
                $lockResult = $doc->CommandResponse->DomainGetRegistrarLockResult ?? null;
                $result['locked'] = strtolower((string) ($lockResult['RegistrarLockStatus'] ?? 'true')) === 'true';
            }

            return $result;
        } catch (\Throwable $e) {
            Log::error("Namecheap XML parse error: {$e->getMessage()}");

            return ['success' => false, 'error' => 'XML parse error'];
        }
    }

    protected function splitDomain(string $domain): array
    {
        $parts = explode('.', $domain, 2);

        return ['sld' => $parts[0] ?? '', 'tld' => $parts[1] ?? ''];
    }

    protected function loadSettings(): array
    {
        try {
            $rows = RegistrarSettings::where('registrar', 'namecheap')->get();
            $settings = [];
            foreach ($rows as $row) {
                $settings[$row->setting] = $row->value;
            }

            return $settings;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Namecheap exposes the authoritative per-domain state through
     * namecheap.domains.getList: the Domain element carries Expires,
     * IsExpired, IsLocked and AutoRenew as attributes. SearchTerm narrows the
     * list to the single domain we care about.
     *
     * Verified against the official Namecheap SDK response fixture
     * (namecheap/go-namecheap-sdk, namecheaptest/fixtures/domains_getList.xml).
     */
    public function syncDomain(Domain $domain): array
    {
        $response = $this->call('namecheap.domains.getList', [
            'SearchTerm' => $domain->domain,
            'PageSize' => 100,
        ]);

        if (! ($response['success'] ?? false)) {
            return ['success' => false, 'message' => $response['error'] ?? 'Namecheap lookup failed.'];
        }

        $row = $response['domains'][strtolower($domain->domain)] ?? null;
        if (! $row) {
            return ['success' => false, 'message' => 'Domain not found in the Namecheap account.'];
        }

        return [
            'success' => true,
            // Namecheap formats dates as MM/DD/YYYY.
            'expiry_date' => $this->parseDate($row['expires'] ?? null),
            'status' => ($row['is_expired'] ?? false) ? 'expired' : 'active',
            'locked' => $row['is_locked'] ?? null,
            'nameservers' => [],
        ];
    }

    private function parseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::createFromFormat('m/d/Y', trim($value))->toDateString();
        } catch (\Throwable) {
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }
    }
}
