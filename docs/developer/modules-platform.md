# Module platform

PNLCS discovers modules from `modules/<type>/<name>/pnlcs.json`. A module
declares what it needs; the platform renders, validates, stores, masks and
retries. A module never edits the core.

This page documents the platform contracts. The fictional reference module is
`tests/Fixtures/AcmeCloud/AcmeCloudModule.php` and is used by the conformance
test and the documentation.

## Principles

- **Declarative.** A module describes data and behaviour; the platform owns UI,
  storage, validation and secrets.
- **No core edits per module.** Discovery, contracts and adapters only.
- **Backward compatible.** A module without the new contracts keeps the legacy
  form, settings and credential map.
- **Secure by default.** Secrets are declared as credentials, stored encrypted
  and never rendered back into a form.
- **Idempotent and observable.** Deterministic idempotency keys, queue
  claim/lease, retry policy, structured logs.

The decision that produced this shape is recorded in [ADR 0001](adr/0001-module-manifest.md).

## Contracts

| Contract | Purpose |
|---|---|
| `ModuleConfigProviderInterface` | `configSchema(scope)` and `credentialRequirement()` |
| `ModuleCapabilitiesInterface` | `capabilities(): list<string>` |
| `ModuleAdminPanelInterface` | `adminAreaPanel`, `adminActions`, `adminServiceFields`, `saveAdminServiceFields` |
| `ModuleClientAreaInterface` | `clientAreaPanel` |
| `ModuleLifecycleInterface` | `install`, `upgrade`, `uninstall` |
| `ModuleProductPanelInterface` | `productPanel`, `productPanelAppliesTo`, `validateProductPanel`, `saveProductPanel` |
| `ModuleOptionSourceInterface` | deprecated: `optionSources(): list<string>` — the manifest's `optionSources` replaces it |
| `ModuleServerFormInterface` | deprecated: `serverFormProfile(): array` — the manifest's `ServerFormProfile` replaces it |
| `ModuleManifestInterface` | `manifest(): ModuleManifest` — one place for the capabilities below |
| `UsageProvider` | `metrics()` (declaration) and `snapshot(Service)` (reading; poller only) |
| `ModuleUsageInterface` | deprecated shim: `usageMetrics()` / `usageSnapshot()` |

The core does not call `ModuleLifecycleInterface` yet: `install()`, `upgrade()`
and `uninstall()` are not run on any event, so a module that needs tables or
data sets them up in its own migrations or service provider. The core reads
`ModuleCapabilitiesInterface` where a module declares it (no built-in does yet;
the reference module and the tests show it in use), and reads configuration
through `ModuleConfigProviderInterface` and the manifest resolver.

Every shipped module type with module-specific settings — server, gateway,
registrar and SSL — now declares its fields on `ModuleConfigProviderInterface`
for its own scope (`server`/`product`, `gateway`, `registrar`, `ssl`). The
`ModuleOptionSourceInterface` and `ModuleServerFormInterface` adapters remain
for modules that have not moved those capabilities to the manifest yet.

A module that owns its product card implements `ModuleProductPanelInterface`
instead of adding fields to the core form. `productPanel()` returns the card,
`productPanelAppliesTo()` says which server types show it (a module may cover
more than its own type — the Panelica card also serves products without a
module and `custom`), and the controller validates and saves every applicable
panel in the same request. The card renders itself, so a module can keep a
composed UI rather than one field per schema entry.

### The manifest

`ModuleManifestInterface` is the preferred entry point: a module answers once
with a `ModuleManifest`, which composes a `ServerFormProfile`, its option
sources, a `UsageProvider` and a reference to a settings schema (a class name or
key, not the schema itself). The manifest wins member by member; the legacy
contracts still answer for what it does not declare, so a module can adopt one
capability at a time.

The platform reads every capability through `ModuleManifestResolver`, so a
manifest module and a legacy module behave the same. Adapter rules: only
declared capabilities are called, their shape is checked (`module:check`
reports an unsafe one), and a declaration that throws counts as absent rather
than breaking a form.

`ModuleUsageInterface` is a thin deprecated shim in 1.x. `UsageProvider`
separates the declaration (`metrics()`, safe at render time) from the reading
(`snapshot()`, called by the poller and the live-usage endpoint only), which
also makes the reading dependency-injectable.

HestiaCP, cPanel, Plesk, DirectAdmin, aaPanel, Vultr, Proxmox and Panelica are
on the usage provider: they declare their metrics there and the poller writes
both the metric rows and the legacy `disk_usage`/`bw_usage` columns. HestiaCP,
cPanel and aaPanel report in bulk per server; Plesk, DirectAdmin and Panelica
report per client; Vultr reports the plan disk as a limit with no used value,
and Proxmox reports its disks and monthly traffic. Panelica also declares its
account counters and live CPU/RAM as metrics. A module on the provider is
polled through it instead of the legacy `usageUpdate()`.

The live response keeps the legacy `disk`, `bandwidth`, `counts`, `cpu` and
`ram` keys, derived from the metrics, so pages and clients that read them keep
working.

To adopt it, a module answers with the capabilities it wants and leaves the
rest on the legacy contracts:

- **Server form**: return a `ServerFormProfile` from `manifest()` instead of
  implementing `ModuleServerFormInterface`.
- **Option sources**: list the methods in `ModuleManifest::optionSources`;
  `module:check` verifies they are public, non-static and take no required
  arguments.
- **Usage**: return a `UsageProvider` whose `metrics()` declares and whose
  `snapshot()` reads. The poller and the live-usage endpoint are the only
  callers of `snapshot()`.
- **Settings**: declare the fields in `configSchema($scope)` for the module's
  scope; the values still live in `ModuleSettings`. The manifest's
  `settingsSchema` reference is reserved for the schema-producer decision
  ([#765](https://github.com/Panelica/pnlcs/issues/765)).
- **Customer panel port**: set `clientPanelPort` when customers sign in on
  another port than the one the module talks to (cPanel: 2083 beside WHM's
  2087). The welcome mail links to it; a module that sets nothing keeps the
  server's port in that link.

A module can keep the legacy methods while it migrates, so the change can be
one capability per pull request. The interfaces are removed in 2.0, after the
deprecation window.

All built-in server modules declare their server-form profile on the manifest;
the core keeps no per-module entry. Gateways, registrars and SSL modules declare
their configuration through `configSchema()` for their own scope, with legacy
`getConfigFields()` kept as the fallback until a module migrates.

`ModuleUsageInterface`, `ModuleServerFormInterface` and
`ModuleOptionSourceInterface` are deprecated adapters in 1.x: a module declares
the same capabilities on the manifest, and the resolver reads the legacy methods
only when the manifest does not. They stay in 1.x so existing modules keep
working and are removed in 2.0, after a deprecation window.

The operational contract of each type stays unchanged: `ServerModuleInterface`,
`GatewayModuleInterface`, `RegistrarModuleInterface`, `SslModuleInterface`,
`AddonModuleInterface`.

## Scopes

A configuration scope decides where values live and whether ordinary secrets
are allowed.

| Scope | Storage | Secrets allowed |
|---|---|---|
| `server` | `servers.settings` | no — use credentials |
| `product` | `products.config_options.modules.<name>` | no — use credentials |
| `gateway` | `gateway_settings` (encrypted) | yes — password / secret fields |
| `registrar` | `registrar_settings` (encrypted) | yes — password / secret fields |
| `ssl` | `ssl_module_settings` (encrypted) | yes — password / secret fields |

These are the scopes the platform renders and stores today. Server modules
answer for `server` and `product`; gateways, registrars and SSL modules each
answer for their own scope. Addons still keep their own settings screens; addon
settings and capabilities are wave W6 in [Module migration](modules-migration.md).

Namespaced product storage avoids collisions between modules. The platform
still reads a flat key of the same name for data written before the platform;
`php artisan module:migrate-config <name> --apply` copies it into the namespace.

## Schema fields

```php
[
    'name' => 'limits.quota_bytes',   // dot notation, stored nested
    'label' => 'acmecloud::fields.quota',
    'type' => 'bytes',
    'default' => null,
    'required' => true,
    'rules' => ['min:0'],
    'options' => ['eu' => 'Europe'],
    'options_source' => 'listPlans',  // optional method on the module
    'visible_if' => ['field' => 'mode', 'equals' => 'live'],
    'description' => '...',
    'group' => 'limits',
    'order' => 10,
    'read_only' => false,
]
```

Types: `text`, `textarea`, `int`, `integer`, `bool`, `boolean`, `select`,
`multiselect`, `url`, `email`, `bytes`, `date`, `password`, `secret`.

The platform normalises the declaration, validates the submitted form, extracts
only declared fields, coerces types and never renders a stored secret back. A dotted name accepts
both a flat key (`limits.quota_bytes`) and a nested array
(`limits` => `quota_bytes`).

`visible_if` is applied when the form is validated and saved: a field whose
condition is not met is neither required nor stored. The form itself still
shows every field, and `group` is kept in the normalised declaration but not
rendered; `order` sorts the fields.

### Dynamic options

A `select` or `multiselect` field may name a public method on the module:

```php
final class MyModule implements ModuleOptionSourceInterface
{
    public function optionSources(): array
    {
        return ['listRegions'];
    }

    public function listRegions(): array
    {
        return ['eu' => 'Europe', 'us' => 'United States'];
    }
}

// schema
['name' => 'region', 'type' => 'select', 'options_source' => 'listRegions']
```

A source **must** be declared in `optionSources()`. The platform refuses to
call anything else, so a typo in the schema cannot reach an unrelated public
method. The declared method must be public, non-static and take no required
arguments; the resolver checks that and fails closed, leaving the static
options in place.

The platform calls the source when the form renders and when it validates, so
the submitted value must be in the live list. Results are capped at 200
entries and cached for 5 minutes; a failing source is logged and cached for 30
seconds. The stored value is always added to the list, so a value the panel no
longer returns is not silently lost. CLI commands such as `module:check` do not
call the source. A dynamic select with an empty list accepts the submitted
value — an offline panel must not make the form unsavable.

A required field the form did not carry may be satisfied by the stored value; a
field the form carried empty is treated as an attempt to clear it.

## Credentials

Secrets never live in ordinary settings. A module declares them separately:

```php
public function credentialRequirement(): array
{
    return [
        'kind' => 'api_key',            // api_key, bearer, token, username_password, none, custom
        'required' => true,
        'label' => 'API Key',
        'fields' => [
            ['key' => 'api_key', 'label' => 'API Key', 'column' => 'password'],
            ['key' => 'signing_secret'],  // no column: the encrypted platform store
        ],
    ];
}
```

A field either maps to an encrypted server column (`username`, `password`,
`access_hash`) or to `module_credentials`. A blank value keeps the stored
secret; a new value replaces it. The platform never renders a stored secret
back. Nothing redacts secrets on the way to logs or queue payloads, so keep
them out of messages, `diagnostics` and log context.

## Results and retries

A module returns:

```php
[
    'success' => false,
    'message' => 'Rate limited',
    'data' => [],
    'retryable' => true,      // null: the platform applies its fallback
    'retry_after' => 120,     // seconds
    'error_code' => 'RATE_LIMIT',
    'diagnostics' => [],      // already redacted
]
```

`ProvisioningService` and `pnlcs:module-queue` honour `retryable` and
`retry_after`. A queue row is claimed atomically (`locked_until`, `locked_by`),
so two workers never run the same action. A permanent refusal
(`retryable = false`) stops the queue and raises one alert.

## Manifest

```json
{
    "name": "acmecloud",
    "type": "server",
    "class": "Modules\\Servers\\AcmeCloud\\AcmeCloudModule",
    "provider": "Modules\\Servers\\AcmeCloud\\AcmeCloudServiceProvider",
    "version": "1.0.0",
    "requires": { "contracts": ["config@1", "panel@1", "retry@1"] }
}
```

A manifest without `class` belongs to a module the core registers itself. The
core's own registrations always win over a discovered manifest.

## Commands

| Command | Purpose |
|---|---|
| `php artisan module:check` | Validate manifests, classes, schemas and credentials |
| `php artisan module:check --type=server --name=acmecloud` | Limit the check |
| `php artisan module:migrate-config acmecloud` | Dry-run legacy product values |
| `php artisan module:migrate-config acmecloud --apply` | Copy them into the namespace |
| `php artisan pnlcs:module-queue` | Process due queue rows |

`module:migration-status` is also rendered in the admin area under
**Configuration → Module platform**: one row per module with its type, source,
configuration status, declared field counts and capabilities. Both views come
from `ModulePlatformReport`, so they cannot drift.

## Migration of existing modules

The platform supports four combinations: built-in/legacy, built-in/new,
discovered/legacy and discovered/new. Existing modules keep working untouched.

A module migrates its configuration surfaces only; business logic is never
rewritten. When a module moves product settings onto the platform, the platform
keeps reading a flat legacy key of the same name until
`module:migrate-config <name> --apply` has copied it into the namespace. There
is no mode that runs the legacy and the new path side by side, and the fallback
has no end date.

## Testing a module

- Unit tests for the schema and pure logic.
- Feature tests with `Http::fake` for every operation outcome.
- Conformance: manifest, schemas, credentials, capabilities, translations.
- Parity: run the same scenario through the legacy and new paths and compare.
- Concurrency: two workers on one queue row.

The reference module and its conformance test:
`tests/Fixtures/AcmeCloud/AcmeCloudModule.php`,
`tests/Feature/AcmeCloudContractTest.php`.
