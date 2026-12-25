<?php

namespace App\Services\Module;

use App\Contracts\GatewayModuleInterface;
use App\Contracts\MailboxClientInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\RegistrarModuleInterface;
use App\Contracts\ServerModuleInterface;
use App\Contracts\SslModuleInterface;
use App\Contracts\TokenizableGatewayInterface;
use App\Models\GatewaySettings;
use App\Models\Setting;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use App\Support\Module\ModuleCredential;
use Illuminate\Support\Facades\Log;

class ModuleRegistry
{
    protected array $serverModules = [];

    protected array $gatewayModules = [];

    protected array $registrarModules = [];

    protected array $sslModules = [];

    /** @var array<string, string> key => class, found by manifest discovery */
    protected array $mailModules = [];

    /** @var array<string, array<string, string>> type => key => manifest path, for modules found by discovery */
    protected array $discovered = [];

    /** @var array<string, string> "type name" => service provider class a discovered module's manifest names */
    protected array $providers = [];

    /** @var array<string, array<string, string>> type => key => the "display_name" a discovered module's manifest gives */
    protected array $displayNames = [];

    /** @var array<string, list<array<string, mixed>>> "type:name:scope" => normalised fields */
    protected array $configSchemas = [];

    /** @var array<string, array<string, mixed>> "type:name" => credential descriptor */
    protected array $credentialDescriptors = [];

    /**
     * How the vendors write their own names. getModuleName() is the lookup key
     * for most built-in modules ("cpanel", "gogetssl"), and ucfirst() of that
     * is not a name anyone would recognise on a form.
     */
    private const DISPLAY_NAMES = [
        'cpanel' => 'cPanel/WHM',
        'aapanel' => 'aaPanel',
        'directadmin' => 'DirectAdmin',
        'hestiacp' => 'HestiaCP',
        'proxmox' => 'Proxmox VE',
        'gogetssl' => 'GoGetSSL',
        'panelicalicense' => 'Panelica Licenses',
    ];

    /** The interface each module type must implement, keyed by manifest type. */
    public const TYPE_CONTRACTS = [
        'server' => ServerModuleInterface::class,
        'gateway' => GatewayModuleInterface::class,
        'registrar' => RegistrarModuleInterface::class,
        'ssl' => SslModuleInterface::class,
        // A mail module IS a mailbox client: its manifest class implements
        // MailboxClientInterface. The type only gets the module discovered,
        // contract-checked and its provider loaded - no core code reads the
        // mail registry. The provider has to replace the container binding
        // with a client that falls back to the shipped IMAP client for the
        // departments the module does not serve.
        'mail' => MailboxClientInterface::class,
    ];

    /**
     * Module names are matched case-insensitively. Stored values disagree on
     * case with the registration keys — the registrar modules write
     * "Namecheap"/"Enom"/"Manual" onto domains while they register themselves
     * as "namecheap"/"enom"/"manual" — so an exact lookup silently returned
     * null and callers fell back to doing nothing remotely.
     */
    private static function key(string $name): string
    {
        return strtolower(trim($name));
    }

    /**
     * Register a module found through its pnlcs.json manifest.
     *
     * Two rules, both chosen on purpose:
     *
     *  - An explicit registration wins. The built-in modules already ship
     *    manifests; today none carries a "class", but the day one does, it
     *    must not silently replace the entry the core registered for it.
     *  - The class must be the kind of module its manifest says it is. A
     *    gateway manifest pointing at a server class would load, pass
     *    class_exists(), and fail only when a customer reached checkout.
     *
     * Returns whether the module was registered.
     */
    public function registerDiscovered(string $type, string $name, string $class, string $manifestPath, string $provider = '', string $displayName = ''): bool
    {
        $contract = self::TYPE_CONTRACTS[$type] ?? null;

        if ($contract === null || $this->has($type, $name) || ! is_a($class, $contract, true)) {
            return false;
        }

        match ($type) {
            'server' => $this->registerServer($name, $class),
            'gateway' => $this->registerGateway($name, $class),
            'registrar' => $this->registerRegistrar($name, $class),
            'ssl' => $this->registerSsl($name, $class),
            'mail' => $this->registerMail($name, $class),
        };

        $this->discovered[$type][self::key($name)] = $manifestPath;

        // The name the module wants on the forms, as the built-ins have theirs
        // in DISPLAY_NAMES: its getModuleName() is the key servers are found
        // by, which makes a poor label.
        if ($displayName !== '') {
            $this->displayNames[$type][self::key($name)] = $displayName;
        }

        // Only a module that was registered brings its provider: one the core
        // shadows, or whose class is not of its type, adds no routes either.
        if ($provider !== '') {
            $this->providers["{$type} ".self::key($name)] = $provider;
        }

        return true;
    }

    /**
     * Service providers of the modules found by their pnlcs.json ("provider"),
     * keyed "type name": routes, views, migrations and scheduled tasks of a
     * module that lives outside the core, so an update does not remove them.
     *
     * @return array<string, string>
     */
    public function discoveredProviders(): array
    {
        return $this->providers;
    }

    public function has(string $type, string $name): bool
    {
        return isset($this->classesOf($type)[self::key($name)]);
    }

    /** Whether this module came from a manifest rather than the core's own list. */
    public function isDiscovered(string $type, string $name): bool
    {
        return isset($this->discovered[$type][self::key($name)]);
    }

    /** @return array<string, string> key => class, for one module type */
    public function classesOf(string $type): array
    {
        return match ($type) {
            'server' => $this->serverModules,
            'gateway' => $this->gatewayModules,
            'registrar' => $this->registrarModules,
            'ssl' => $this->sslModules,
            'mail' => $this->mailModules,
            default => [],
        };
    }

    public function registerServer(string $name, string $class): void
    {
        $this->serverModules[self::key($name)] = $class;
    }

    public function registerGateway(string $name, string $class): void
    {
        $this->gatewayModules[self::key($name)] = $class;
    }

    public function registerRegistrar(string $name, string $class): void
    {
        $this->registrarModules[self::key($name)] = $class;
    }

    public function registerSsl(string $name, string $class): void
    {
        $this->sslModules[self::key($name)] = $class;
    }

    public function registerMail(string $name, string $class): void
    {
        $this->mailModules[self::key($name)] = $class;
    }

    /**
     * The server modules this installation has, for the product form to offer.
     *
     * @return array<string, string> registration key => display name
     */
    public function serverModuleNames(bool $includeSwitchedOff = false): array
    {
        $names = [];

        foreach (array_keys($this->serverModules) as $key) {
            if (! $includeSwitchedOff && $this->isSwitchedOff('server', $key)) {
                continue;
            }

            try {
                // getModuleName() is the lookup key for most modules, which
                // makes a poor label; only use it when it says something more.
                $name = (string) ($this->getServerModule($key)?->getModuleName() ?? '');
                $names[$key] = self::DISPLAY_NAMES[$key]
                    ?? $this->displayNames['server'][$key]
                    ?? (strtolower($name) === $key || $name === '' ? ucfirst($key) : $name);
            } catch (\Throwable) {
                $names[$key] = ucfirst($key);
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * The SSL modules this installation offers, for the product form.
     *
     * @return array<string, string> registration key => display name
     */
    public function sslModuleNames(bool $includeSwitchedOff = false): array
    {
        $names = [];

        foreach (array_keys($this->sslModules) as $key) {
            if (! $includeSwitchedOff && $this->isSwitchedOff('ssl', $key)) {
                continue;
            }
            try {
                $name = (string) ($this->getSslModule($key)?->getModuleName() ?? '');
                $names[$key] = self::DISPLAY_NAMES[$key]
                    ?? $this->displayNames['ssl'][$key]
                    ?? (strtolower($name) === $key || $name === '' ? ucfirst($key) : $name);
            } catch (\Throwable) {
                $names[$key] = ucfirst($key);
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * Whether an operator switched this server or SSL module off on the
     * modules screen. Off means "do not offer it when choosing a module";
     * nothing already using it is affected, and ModuleSwitchboard refuses to
     * switch off a module anything uses.
     *
     * Gateways, registrars and addons are not asked here: each has had its own
     * switch for longer, read where it matters (see ModuleSwitchboard).
     */
    public function isSwitchedOff(string $type, string $name): bool
    {
        try {
            return Setting::get(self::switchKey($type, $name), '0') === '1';
        } catch (\Throwable) {
            // Install and migrate run before the settings table exists.
            return false;
        }
    }

    public function switchOff(string $type, string $name, bool $off): void
    {
        Setting::set(self::switchKey($type, $name), $off ? '1' : '0', 'modules');
    }

    private static function switchKey(string $type, string $name): string
    {
        return 'module_'.$type.'_'.self::key($name).'_off';
    }

    /**
     * Which credential a server module signs in with.
     *
     * 'token'  → the API key field, and nothing else will do
     * 'either' → an API key or a password
     * 'none'   → neither (a bare record, no remote calls)
     */
    public function serverCredentialRequirement(?string $type): string
    {
        return match (self::key((string) $type)) {
            'cpanel', 'panelica', 'plesk', 'proxmox', 'vultr', 'aapanel' => 'token',
            'directadmin', 'hestiacp' => 'either',
            default => 'none',
        };
    }

    /**
     * The normalised configuration fields a server module declares for one
     * scope. An empty list means the module has no platform schema and the
     * caller keeps the legacy form.
     *
     * @return list<array<string, mixed>>
     */
    public function serverConfigFields(string $name): array
    {
        return $this->configFields('server', $name, ConfigScope::Server);
    }

    /**
     * The product configuration fields a server module declares.
     *
     * @return list<array<string, mixed>>
     */
    public function productConfigFields(string $name): array
    {
        return $this->configFields('server', $name, ConfigScope::Product);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function configFields(string $type, string $name, ConfigScope $scope): array
    {
        $cacheKey = self::key($type).':'.self::key($name).':'.$scope->value;
        if (array_key_exists($cacheKey, $this->configSchemas)) {
            return $this->configSchemas[$cacheKey];
        }

        $module = $this->moduleOf($type, $name);
        if (! $module instanceof ModuleConfigProviderInterface) {
            return $this->configSchemas[$cacheKey] = [];
        }

        try {
            $fields = (new ModuleConfigSchema)->normalize($module->configSchema($scope->value), $scope);
        } catch (\Throwable $exception) {
            Log::warning('Module config schema is invalid', [
                'module' => self::key($name),
                'type' => self::key($type),
                'scope' => $scope->value,
                'error' => $exception::class,
            ]);
            $fields = [];
        }

        return $this->configSchemas[$cacheKey] = $fields;
    }

    /**
     * The credential declaration of a server module, or an empty array when
     * the module does not declare one (the legacy credential map still applies).
     *
     * @return array<string, mixed>
     */
    public function serverCredentialDescriptor(string $name): array
    {
        return $this->credentialDescriptor('server', $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialDescriptor(string $type, string $name): array
    {
        $cacheKey = self::key($type).':'.self::key($name);
        if (array_key_exists($cacheKey, $this->credentialDescriptors)) {
            return $this->credentialDescriptors[$cacheKey];
        }

        $module = $this->moduleOf($type, $name);
        if (! $module instanceof ModuleConfigProviderInterface) {
            return $this->credentialDescriptors[$cacheKey] = [];
        }

        try {
            $descriptor = ModuleCredential::normalize($module->credentialRequirement());
            // "none" means the module declares no platform credential and the
            // legacy map still applies; an empty array is that signal.
            if ($descriptor['kind'] === 'none') {
                $descriptor = [];
            }
        } catch (\Throwable $exception) {
            Log::warning('Module credential declaration is invalid', [
                'module' => self::key($name),
                'type' => self::key($type),
                'error' => $exception::class,
            ]);
            // Empty, as for "none": the legacy credential checks still apply.
            // none() is a non-empty array, which callers read as "the module
            // declares its credentials", so the server was saved with no
            // credential check at all.
            $descriptor = [];
        }

        return $this->credentialDescriptors[$cacheKey] = $descriptor;
    }

    private function moduleOf(string $type, string $name): ?object
    {
        return match (self::key($type)) {
            'server' => $this->getServerModule($name),
            'gateway' => $this->getGatewayModule($name),
            'registrar' => $this->getRegistrarModule($name),
            'ssl' => $this->getSslModule($name),
            default => null,
        };
    }

    /**
     * Whether a server module works through server records (Setup -> Servers).
     * A module that sells through an account kept somewhere else - a license
     * reseller account - says needsServerRecord(): false; it is then not
     * offered as a server type, and the product form asks it for its plans
     * without a server.
     */
    public function usesServerRecords(string $name): bool
    {
        $class = $this->serverModules[self::key($name)] ?? null;
        if ($class === null || ! method_exists($class, 'needsServerRecord')) {
            return true;
        }

        try {
            return (bool) app($class)->needsServerRecord();
        } catch (\Throwable) {
            return true;
        }
    }

    public function getServerModule(string $name): ?ServerModuleInterface
    {
        $class = $this->serverModules[self::key($name)] ?? null;

        return $class ? app($class) : null;
    }

    /**
     * The gateways that are switched on and have what they need to work.
     *
     * Being ticked active is one setting; the keys a gateway authenticates
     * with are others, and offering one without them means the customer picks
     * it and the payment fails at the last step, after the order is placed.
     * The modules already declare their required fields.
     *
     * @return array<int, string>
     */
    public function usableGateways(): array
    {
        $stored = GatewaySettings::all()->groupBy('gateway');

        $usable = [];

        foreach ($stored as $gateway => $rows) {
            $values = $rows->filter(fn ($row) => trim((string) $row->value) !== '')
                ->pluck('value', 'setting');

            if ((string) ($values['active'] ?? '0') !== '1') {
                continue;
            }

            $module = $this->getGatewayModule((string) $gateway);

            if (! $module) {
                continue;
            }

            if ($this->missingGatewaySettings($module, $values->all()) !== []) {
                continue;
            }

            $usable[] = (string) $gateway;
        }

        return $usable;
    }

    /**
     * The required settings of a gateway that hold no value: why a gateway
     * that is switched on is not offered to customers. The settings screen
     * shows the same list, so the operator sees it where they set it.
     *
     * @param  array<string, mixed>  $values  setting => stored value
     * @return list<string> the labels of the missing fields
     */
    public function missingGatewaySettings(object $module, array $values): array
    {
        $fields = $module instanceof ModuleConfigProviderInterface
            ? $this->configFields('gateway', (string) $module->getModuleName(), ConfigScope::Gateway)
            : [];
        if ($fields === []) {
            $fields = (array) $module->getConfigFields();
        }

        return collect($fields)
            ->filter(fn ($field) => $field['required'] ?? false)
            ->reject(fn ($field) => trim((string) ($values[$field['name']] ?? '')) !== '')
            ->map(fn ($field) => (string) ($field['label'] ?? $field['name']))
            ->values()
            ->all();
    }

    /**
     * The usable gateways that can also store a card and charge it later.
     *
     * Two questions in one place, because the two screens that ask it must
     * never disagree. The charger asks it to decide what it may present a card
     * to; the client portal asks it to decide whether to offer to store a card
     * at all. A portal that offered storage for a gateway the charger cannot
     * use would collect card details for nothing, and a charger that reached
     * for a gateway the portal never offered would charge a card the customer
     * has not agreed to store.
     *
     * isTokenised() is not the test. It says a gateway keeps a handle to a
     * card; it says nothing about charging that handle with nobody watching,
     * which is a different promise with different failure modes, so the
     * capability interface is what is asked.
     *
     * @return array<string, TokenizableGatewayInterface> keyed by lower-case gateway name
     */
    public function tokenisedGateways(): array
    {
        $found = [];

        foreach ($this->usableGateways() as $name) {
            $module = $this->getGatewayModule($name);

            if ($module instanceof TokenizableGatewayInterface) {
                $found[self::key($name)] = $module;
            }
        }

        return $found;
    }

    /**
     * Could this gateway ever detach a stored card, whatever its settings say?
     *
     * A CAPABILITY QUESTION, DELIBERATELY NOT A CONFIGURATION ONE, and the
     * difference is the whole point. tokenisedGateways() answers "is this
     * gateway switched on and does it have its keys", which changes minute to
     * minute: an operator rotating a secret key would, if that were the test,
     * turn every card removed in those five minutes into a card PNLCS never
     * asks the gateway to let go of. This asks whether the module implements
     * the interface at all, which is a fact about the code and cannot be true
     * one morning and false the next.
     *
     * The class string is tested rather than an instance, so asking costs no
     * container resolution and no gateway construction.
     *
     * A gateway with no module registered answers false. Nothing in this
     * installation could carry out a detach for it, and recording a request
     * that nothing can perform is exactly the failure this exists to stop.
     */
    public function canDetachStoredMethods(string $name): bool
    {
        $class = $this->gatewayModules[self::key($name)] ?? null;

        return $class !== null && is_a($class, TokenizableGatewayInterface::class, true);
    }

    public function getGatewayModule(string $name): ?GatewayModuleInterface
    {
        $class = $this->gatewayModules[self::key($name)] ?? null;

        return $class ? app($class) : null;
    }

    public function getRegistrarModule(string $name): ?RegistrarModuleInterface
    {
        $class = $this->registrarModules[self::key($name)] ?? null;

        return $class ? app($class) : null;
    }

    public function getSslModule(string $name): ?SslModuleInterface
    {
        $class = $this->sslModules[self::key($name)] ?? null;

        return $class ? app($class) : null;
    }

    public function resolveServer(string $name): ?ServerModuleInterface
    {
        return $this->getServerModule($name);
    }

    public function resolveGateway(string $name): ?GatewayModuleInterface
    {
        return $this->getGatewayModule($name);
    }

    public function resolveSsl(string $name): ?SslModuleInterface
    {
        return $this->getSslModule($name);
    }

    public function getServerModules(): array
    {
        return array_keys($this->serverModules);
    }

    public function getGatewayModules(): array
    {
        return array_keys($this->gatewayModules);
    }

    public function getRegistrarModules(): array
    {
        return array_keys($this->registrarModules);
    }

    public function getSslModules(): array
    {
        return array_keys($this->sslModules);
    }

    /**
     * The installed mail transports (manifest type "mail").
     *
     * @return list<string>
     */
    public function getMailModules(): array
    {
        return array_keys($this->mailModules);
    }
}
