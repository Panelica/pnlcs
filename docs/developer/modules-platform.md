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
| `ModuleOptionSourceInterface` | `optionSources(): list<string>` — methods usable as `options_source` |
| `ModuleServerFormInterface` | `serverFormProfile(): array` — standard server fields a type uses |

The core does not call `ModuleLifecycleInterface` yet: `install()`, `upgrade()`
and `uninstall()` are not run on any event, so a module that needs tables or
data sets them up in its own migrations or service provider. The core reads
`ModuleCapabilitiesInterface`, `ModuleOptionSourceInterface` and
`ModuleServerFormInterface`; no built-in module implements them yet, and the
reference module and the tests show them in use.

A module that owns its product card implements `ModuleProductPanelInterface`
instead of adding fields to the core form. `productPanel()` returns the card,
`productPanelAppliesTo()` says which server types show it (a module may cover
more than its own type — the Panelica card also serves products without a
module and `custom`), and the controller validates and saves every applicable
panel in the same request. The card renders itself, so a module can keep a
composed UI rather than one field per schema entry.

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

These are the two scopes the platform renders and stores today. Gateways,
registrars, SSL modules and addons keep their own settings screens; scopes for
them are planned (see the waves in [Module migration](modules-migration.md)).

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
