<?php

namespace Modules\Servers\CPanel;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleManifestInterface;
use App\Contracts\UsageProvider;
use App\Models\Server;
use App\Models\Service;
use App\Support\Module\ModuleManifest;
use App\Support\Module\ServerFormProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Servers\AbstractServerModule;

class CPanelModule extends AbstractServerModule implements ModuleConfigProviderInterface, ModuleManifestInterface, UsageProvider
{
    /** @var array<int, array{disk: array<string, array<string, mixed>>, bw: array<string, array<string, mixed>>}> */
    private array $usageCache = [];

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(serverForm: new ServerFormProfile(
            username: true,
            passwordLabel: 'Password',
            passwordPlaceholder: 'Not needed - the API token is used',
            hashLabel: 'API Token',
            hashPlaceholder: 'WHM → Development → Manage API Tokens',
            hint: '<strong>cPanel/WHM:</strong> username is the WHM account (usually <code>root</code>); create the token under <em>WHM → Development → Manage API Tokens</em> and paste it into the API Token field. Port 2087.',
            port: 2087,
        ), usage: $this, clientPanelPort: 2083);
    }

    /**
     * The server form's "check the certificate" box.
     *
     * @return list<array<string, mixed>>
     */
    public function configSchema(string $scope): array
    {
        return $this->certificateCheckSchema($scope);
    }

    /**
     * Credentials stay in the standard server columns.
     *
     * @return array<string, mixed>
     */
    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }

    /**
     * Disk and bandwidth, in bytes on the platform side; the legacy columns
     * keep their megabytes.
     *
     * @return list<array<string, mixed>>
     */
    public function metrics(): array
    {
        return [
            [
                'key' => 'disk',
                'label' => 'client.services.disk_usage',
                'unit' => 'bytes',
                'icon' => 'fa-hard-drive',
                'icon_client' => 'ri-hard-drive-2-line',
                'legacy_used' => 'disk_usage',
                'legacy_limit' => 'disk_limit',
            ],
            [
                'key' => 'bandwidth',
                'label' => 'client.services.bandwidth_usage',
                'unit' => 'bytes',
                'icon' => 'fa-exchange-alt',
                'icon_client' => 'ri-exchange-line',
                'legacy_used' => 'bw_usage',
                'legacy_limit' => 'bw_limit',
            ],
        ];
    }

    /**
     * @return array<string, array{used: int|null, limit: int|null}>
     */
    public function snapshot(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return [];
        }

        $data = $this->usageData($server);
        $username = strtolower((string) (
            $this->getModuleData($service)['cpanel_username'] ?? $service->username ?? ''
        ));

        $account = $username !== '' ? ($data['disk'][$username] ?? null) : null;
        $bandwidth = $username !== '' ? ($data['bw'][$username] ?? null) : null;

        if (! $account && ! $bandwidth) {
            return [];
        }

        $megabytes = static function ($value): ?int {
            if ($value === null || strcasecmp((string) $value, 'unlimited') === 0) {
                return null;
            }

            return (int) $value;
        };
        $toBytes = static fn (?int $mb): ?int => $mb === null ? null : $mb * 1048576;

        $diskUsed = $account !== null ? $megabytes($account['diskused'] ?? null) : null;
        $diskLimit = $account !== null ? $megabytes($account['disklimit'] ?? null) : null;

        // showbw answers in bytes; a limit of zero means unlimited. Convert to
        // megabytes first so the legacy column is written with the same
        // rounding usageUpdate() used.
        $bwUsed = $bandwidth !== null ? (int) round(((float) ($bandwidth['totalbytes'] ?? 0)) / 1048576) : null;
        $bwLimitRaw = $bandwidth !== null ? (float) ($bandwidth['limit'] ?? 0) : 0;
        $bwLimit = $bwLimitRaw > 0 ? (int) round($bwLimitRaw / 1048576) : null;

        return [
            'disk' => ['used' => $toBytes($diskUsed), 'limit' => $toBytes($diskLimit)],
            'bandwidth' => ['used' => $toBytes($bwUsed), 'limit' => $toBytes($bwLimit)],
        ];
    }

    /** How long one reading of a server's accounts answers for, in seconds. */
    public const USAGE_CACHE_SECONDS = 60;

    /**
     * listaccts and showbw once per server per poll, however many accounts it
     * has.
     *
     * Both calls list every account on the server. The poller makes them once
     * a run; a customer's service page asks for one account, and each view
     * (and each refresh) made both calls again. A reading is therefore kept
     * for a minute, shared between requests, with only the four figures that
     * are used. A failed reading is not kept.
     *
     * @return array{disk: array<string, array<string, mixed>>, bw: array<string, array<string, mixed>>}
     */
    private function usageData(Server $server): array
    {
        $id = (int) $server->id;

        if (! array_key_exists($id, $this->usageCache)) {
            $key = 'cpanel:usage:'.$id;
            $data = Cache::get($key);

            if (! is_array($data)) {
                $data = [
                    'disk' => $this->onlyFields($this->indexByUser($this->call($server, 'listaccts')), ['diskused', 'disklimit']),
                    'bw' => $this->onlyFields($this->indexByUser($this->call($server, 'showbw')), ['totalbytes', 'limit']),
                ];
                if ($data['disk'] !== [] || $data['bw'] !== []) {
                    Cache::put($key, $data, self::USAGE_CACHE_SECONDS);
                }
            }

            $this->usageCache[$id] = $data;
        }

        return $this->usageCache[$id];
    }

    /**
     * @param  array<string, array<string, mixed>>  $accounts
     * @param  list<string>  $fields
     * @return array<string, array<string, mixed>>
     */
    private function onlyFields(array $accounts, array $fields): array
    {
        return array_map(static fn (array $account): array => array_intersect_key($account, array_flip($fields)), $accounts);
    }

    public function getModuleName(): string
    {
        return 'cpanel';
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'username',   'label' => 'WHM Username (root)',  'type' => 'text'],
            ['name' => 'api_token',  'label' => 'WHM API Token',        'type' => 'password'],
        ];
    }

    // -------------------------------------------------------------------------
    // HTTP helpers
    // -------------------------------------------------------------------------

    private function baseUrl(Server $server): string
    {
        $port = $server->port ?: 2087;

        return "https://{$this->serverHost($server)}:{$port}/json-api/";
    }

    /**
     * WHM takes an API token or the account's own password, and the server form
     * calls the token "Optional". Sending "whm root:" with an empty token
     * failed every call for an operator who had filled in the password.
     */
    private function authHeader(Server $server): string
    {
        $user = (string) ($server->username ?: 'root');
        $token = trim((string) $server->access_hash);

        if ($token !== '') {
            return "whm {$user}:{$token}";
        }

        return 'Basic '.base64_encode($user.':'.(string) $server->password);
    }

    private function call(Server $server, string $function, array $params = []): array
    {
        $params['api.version'] = 1;
        $url = $this->baseUrl($server).$function;

        $resp = Http::withHeaders(['Authorization' => $this->authHeader($server)])
            ->withOptions(['verify' => $this->checksCertificate($server)])
            ->timeout(60)
            ->asForm()
            ->post($url, $params);

        if (! $resp->successful()) {
            Log::error("CPanelModule::{$function} HTTP error", ['status' => $resp->status(), 'body' => $resp->body()]);

            return ['success' => false, 'message' => "WHM API HTTP error {$resp->status()}", 'raw' => []];
        }

        $json = $resp->json() ?? [];
        $result = (int) ($json['metadata']['result'] ?? $json['result'] ?? 0);

        return [
            'success' => $result === 1,
            'message' => $json['metadata']['reason'] ?? $json['reason'] ?? ($result === 1 ? 'OK' : 'WHM API call failed'),
            'raw' => $json['data'] ?? $json,
        ];
    }

    // -------------------------------------------------------------------------
    // Interface implementation
    // -------------------------------------------------------------------------

    public function create(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $client = $service->client;
        $domain = $service->domain;
        $product = $service->product;

        if (! $client || ! $domain) {
            return $this->buildResult(false, 'Service is missing client or domain.');
        }

        // WHM username: lowercase alphanumeric, must start with a letter, max 8 chars
        $username = preg_replace('/[^a-z0-9]/', '', strtolower(explode('.', $domain)[0]));
        $username = ltrim($username, '0123456789') ?: 'u'.$service->id;
        $username = substr($username, 0, 8);

        $password = $service->password ?: bin2hex(random_bytes(8));
        $package = $this->getRemotePackage($service);

        $params = [
            'username' => $username,
            'domain' => $domain,
            'password' => $password,
            'contactemail' => $client->email,
        ];
        if ($package) {
            $params['plan'] = $package; // only send a plan when one is configured
        }

        // Retry with a numeric suffix when the username is already taken
        $result = $this->call($server, 'createacct', $params);
        $attempt = 1;
        while (! $result['success'] && $attempt <= 3 && stripos($result['message'], 'already') !== false) {
            $params['username'] = substr($username, 0, 7 - strlen((string) $attempt)).$attempt;
            $result = $this->call($server, 'createacct', $params);
            $attempt++;
        }
        $username = $params['username'];

        if (! $result['success']) {
            return $this->buildResult(false, "cPanel account creation failed: {$result['message']}");
        }

        $this->setModuleData($service, ['cpanel_username' => $username]);
        $service->update(['username' => $username, 'password' => $password, 'status' => 'active']);

        $out = $this->buildResult(true, 'cPanel account created successfully.', ['cpanel_username' => $username]);
        $this->logAction($service, 'create', $out);

        return $out;
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $data = $this->getModuleData($service);
        $username = $data['cpanel_username'] ?? $service->username;

        if (! $username) {
            return $this->buildResult(false, 'cPanel username not found in service notes.');
        }

        $result = $this->call($server, 'suspendacct', ['user' => $username, 'reason' => $reason]);

        if (! $result['success']) {
            return $this->buildResult(false, "Suspend failed: {$result['message']}");
        }

        $service->update(['status' => 'suspended', 'suspension_date' => now(), 'suspension_reason' => $reason]);
        $out = $this->buildResult(true, 'cPanel account suspended.');
        $this->logAction($service, 'suspend', $out);

        return $out;
    }

    public function unsuspend(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $data = $this->getModuleData($service);
        $username = $data['cpanel_username'] ?? $service->username;

        if (! $username) {
            return $this->buildResult(false, 'cPanel username not found in service notes.');
        }

        $result = $this->call($server, 'unsuspendacct', ['user' => $username]);

        if (! $result['success']) {
            return $this->buildResult(false, "Unsuspend failed: {$result['message']}");
        }

        $service->update(['status' => 'active', 'suspension_date' => null, 'suspension_reason' => null]);
        $out = $this->buildResult(true, 'cPanel account unsuspended.');
        $this->logAction($service, 'unsuspend', $out);

        return $out;
    }

    public function terminate(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $data = $this->getModuleData($service);
        $username = $data['cpanel_username'] ?? $service->username;

        if (! $username) {
            return $this->buildResult(false, 'cPanel username not found in service notes.');
        }

        // Say what happens to the DNS zone rather than leaving it to whatever
        // the server's default is.
        $result = $this->call($server, 'removeacct', ['user' => $username, 'keepdns' => 0]);

        if (! $result['success']) {
            return $this->buildResult(false, "Terminate failed: {$result['message']}");
        }

        $service->update(['status' => 'terminated', 'termination_date' => now()]);
        $out = $this->buildResult(true, 'cPanel account terminated.');
        $this->logAction($service, 'terminate', $out);

        return $out;
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $data = $this->getModuleData($service);
        $username = $data['cpanel_username'] ?? $service->username;

        if (! $username) {
            return $this->buildResult(false, 'cPanel username not found in service notes.');
        }

        // Published clients disagree on whether the field is pass or password;
        // WHM ignores what it does not know, so send both and one of them is
        // right on every version. db_pass_update carries the change through to
        // the account's database users, which is what an operator means by
        // "change the password".
        $result = $this->call($server, 'passwd', [
            'user' => $username,
            'pass' => $newPassword,
            'password' => $newPassword,
            'db_pass_update' => 1,
        ]);

        if (! $result['success']) {
            return $this->buildResult(false, "Password change failed: {$result['message']}");
        }

        $service->update(['password' => $newPassword]);
        $out = $this->buildResult(true, 'Password changed successfully.');
        $this->logAction($service, 'changePassword', $out);

        return $out;
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No cPanel/WHM server configured.');
        }

        $data = $this->getModuleData($service);
        $username = $data['cpanel_username'] ?? $service->username;

        if (! $username) {
            return $this->buildResult(false, 'cPanel username not found in service notes.');
        }

        $config = is_string($newPackage['config_options'] ?? null)
            ? json_decode($newPackage['config_options'], true)
            : ($newPackage['config_options'] ?? []);
        $packageName = $config['cpanel_package'] ?? $config['package_name'] ?? null;

        if (! $packageName) {
            return $this->buildResult(false, 'New product does not have a cpanel_package configured.');
        }

        $result = $this->call($server, 'changepackage', ['user' => $username, 'pkg' => $packageName]);

        if (! $result['success']) {
            return $this->buildResult(false, "Package change failed: {$result['message']}");
        }

        $out = $this->buildResult(true, 'Package changed successfully.');
        $this->logAction($service, 'changePackage', $out);

        return $out;
    }

    /**
     * Disk and bandwidth for every account this server hosts.
     *
     * Two calls, not one per account: listaccts carries the disk figures and
     * showbw the bandwidth. accountsummary - which this used to ask, once per
     * service - does not return bandwidth at all, so bw_usage and bw_limit
     * were never written and the overage billing that reads them could not
     * fire.
     */
    public function usageUpdate(Server $server): array
    {
        $services = Service::where('server_id', $server->id)
            ->where('status', 'active')
            ->get();

        if ($services->isEmpty()) {
            return ['updated' => 0, 'errors' => 0];
        }

        $disk = $this->indexByUser($this->call($server, 'listaccts'));
        $bandwidth = $this->indexByUser($this->call($server, 'showbw'));

        if ($disk === [] && $bandwidth === []) {
            return ['updated' => 0, 'errors' => $services->count()];
        }

        $updated = 0;
        $errors = 0;

        foreach ($services as $service) {
            $data = $this->getModuleData($service);
            $username = strtolower((string) ($data['cpanel_username'] ?? $service->username ?? ''));

            if ($username === '') {
                $errors++;

                continue;
            }

            $account = $disk[$username] ?? null;
            $bw = $bandwidth[$username] ?? null;

            if (! $account && ! $bw) {
                // The account is gone from the server, or was never made.
                $errors++;

                continue;
            }

            $updateData = [];

            // "1024M", "0M", or "unlimited".
            foreach (['diskused' => 'disk_usage', 'disklimit' => 'disk_limit'] as $key => $column) {
                $value = $account[$key] ?? null;

                if ($value !== null && strcasecmp((string) $value, 'unlimited') !== 0) {
                    $updateData[$column] = (int) $value;
                }
            }

            // showbw answers in bytes, and a limit of zero means unlimited.
            if ($bw) {
                $updateData['bw_usage'] = (int) round(((float) ($bw['totalbytes'] ?? 0)) / 1048576);

                $limit = (float) ($bw['limit'] ?? 0);

                if ($limit > 0) {
                    $updateData['bw_limit'] = (int) round($limit / 1048576);
                }
            }

            if ($updateData !== []) {
                $service->update($updateData);
                $updated++;
            }
        }

        return ['updated' => $updated, 'errors' => $errors];
    }

    /**
     * @param  array{success: bool, raw: mixed}  $result
     * @return array<string, array<string, mixed>>
     */
    private function indexByUser(array $result): array
    {
        if (! ($result['success'] ?? false)) {
            return [];
        }

        $accounts = $result['raw']['acct'] ?? [];
        $indexed = [];

        foreach ($accounts as $account) {
            $user = $account['user'] ?? null;

            if ($user) {
                $indexed[strtolower((string) $user)] = $account;
            }
        }

        return $indexed;
    }

    /**
     * WHM's packages, as the product form offers them.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function listPackages(Server $server): array
    {
        $result = $this->call($server, 'listpkgs');

        if (! ($result['success'] ?? false)) {
            return [];
        }

        $packages = $result['raw']['pkg'] ?? [];
        $out = [];

        foreach ($packages as $pkg) {
            $name = $pkg['name'] ?? null;

            if (! $name) {
                continue;
            }

            $quota = $pkg['QUOTA'] ?? null;
            $mail = $pkg['MAXPOP'] ?? null;
            $detail = array_filter([
                $quota !== null ? 'disk '.$quota : null,
                $mail !== null ? 'email '.$mail : null,
            ]);

            $out[] = [
                'id' => $name,
                'name' => $detail === [] ? $name : $name.' ('.implode(', ', $detail).')',
            ];
        }

        usort($out, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $out;
    }

    public function testConnection(Server $server): bool
    {
        try {
            $result = $this->call($server, 'version');

            return $result['success'];
        } catch (\Throwable $e) {
            Log::error('CPanelModule::testConnection exception', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
