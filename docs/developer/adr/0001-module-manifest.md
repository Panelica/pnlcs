# ADR 0001: one module manifest for capability declaration

- **Status:** Accepted
- **Date:** 2026-12-08
- **Decision:** the manifest owns capability declaration; `App\Support\ModuleSettings` stays the storage and sanitisation layer
- **Related:** [#554](https://github.com/Panelica/pnlcs/issues/554) (RFC), [#550](https://github.com/Panelica/pnlcs/pull/550) (server-form profiles, option sources), [#552](https://github.com/Panelica/pnlcs/pull/552) (usage metrics), [Module platform](../modules-platform.md)

## Context

Four surfaces now answer a variant of "what can this module do?":

| Surface | Declares |
|---|---|
| `ModuleServerFormInterface::serverFormProfile()` | which standard server fields a module type shows, their labels, placeholders and default port |
| `ModuleOptionSourceInterface::optionSources()` | which module methods may feed a dynamic `options_source` select |
| `ModuleUsageInterface::usageMetrics()` / `usageSnapshot()` | how usage is labelled, normalised and fetched (held in #552) |
| `App\Support\ModuleSettings` | the rules for a module's key/value settings bag: sanitising, secrets, limits |

Each is small and reasonable on its own, but they are registered and read in
different places: `ConfigController` collects server-form profiles,
`ModuleConfigService` resolves option sources, usage polling calls static
methods on the module class, and settings screens share
`ModuleSettings::sanitise()`. There is no single place to ask what a module
can do, and adding a capability means touching another contract, another
caller and another test.

Two of the surfaces carry concrete problems:

- `usageSnapshot()` performs I/O (HTTP, database) from a **static** method.
  It cannot be mocked, takes no dependencies, and has no per-module timeout,
  circuit breaker or retry policy owned by the platform.
- Usage payloads are loose arrays normalised at runtime. A field rename is a
  silent break for consumers, and there is no schema version.

## Decision

1. **Capability declaration moves to one aggregate contract:**
   `ModuleManifestInterface::manifest(): ModuleManifest`.
2. **The manifest composes typed values**, not a god object: a
   `ServerFormProfile`, a list of option sources, a usage provider, and a
   reference to a settings schema.
3. **`ModuleSettings` stays what it is:** storage, sanitisation, secrets and
   limits for a module's key/value bag. It does not own capability
   declaration.
4. **The existing interfaces stay in 1.x.** A resolver adapts them into the
   manifest, so every module written today keeps working unchanged and can
   migrate one capability at a time. No module has to change for the
   platform to accept the manifest.
5. **Usage is reworked on `UsageProvider` before the usage contract ships.**
   #552 is held and moves onto the manifest: `metrics()` declares,
   `snapshot(Service)` performs I/O and is non-static, so it can be
   dependency-injected and called only by the poller.
   `ModuleUsageInterface` becomes a thin deprecated shim.
6. **Deprecation:** the old interfaces are documented as deprecated in 1.x
   and removed only in 2.0, after a deprecation window. No breaking change
   in 1.x.

## Shape

```php
interface ModuleManifestInterface
{
    public function manifest(): ModuleManifest;
}

final class ModuleManifest
{
    public function __construct(
        public readonly ?ServerFormProfile $serverForm = null,
        public readonly array $optionSources = [],
        public readonly ?UsageProvider $usage = null,
        public readonly ?string $settingsSchema = null,
    ) {}
}
```

`settingsSchema` is a **reference** (a class name or a schema key), not the
schema itself. Who produces that schema is a later question and does not
change the manifest's shape, which is the property that makes the aggregate
cheap to adopt.

## Adapter rules

- The resolver reads a legacy interface only when the module does not provide
  the corresponding manifest member. A module may declare a server-form
  profile on the manifest and keep the legacy option sources.
- A capability method is called at render or validate time **only when the
  module declared it for that purpose**, and its return shape is checked
  before the call. An undeclared or malformed declaration is a checker
  finding, not a runtime error.
- The resolver output and the legacy path must be observationally equal: the
  same profile, the same sources, the same metric names and units.
- `ModuleSettings` is untouched: the manifest may point at a settings schema,
  but reading, sanitising and storing the values stays where it is.

## Acceptance criteria (phase 1)

1. A fixture module implementing today's four interfaces keeps working
   **unchanged** in the same suite. The resolver output is compared against
   direct calls on that fixture, so adapter drift fails the build.
2. The resolver makes no undeclared calls, and shape-checks what it calls.
3. `UsageProvider` keeps declaration (`metrics()`) separate from I/O
   (`snapshot()`); the poller is the only caller of the latter.
4. The deprecation policy is documented; nothing breaks in 1.x.
5. `module:check`, `module:migration-status` and the admin module platform
   page keep working. They read the resolver, not the individual interfaces.

## Consequences

- One place answers "what can this module do?"; a new capability no longer
  needs a new contract plus a new caller in the core.
- #552 is reworked and merged on top of the manifest, with
  `ModuleUsageInterface` left as a shim and the `legacy_used` /
  `legacy_limit` billing columns untouched.
- The built-in modules may stay on the legacy interfaces until a separate
  change moves them; migration remains per capability and reviewable.
- The manifest is data: it composes small typed values and can be serialised,
  cached and checked without calling a module's I/O.

## Follow-up work

Phase 1 is the manifest, the adapter resolver and the usage rework. What
remains, in order:

1. **Land the ADR and the usage rework.** This document merges first; #552
   then merges on the manifest, with `ModuleUsageInterface` as the shim.
2. **Adopt the manifest in the built-in modules**, one capability at a time
   and one reviewable change per module: server-form profile, then option
   sources, then usage. Each change keeps the parity tests that prove the
   behaviour did not move (the Proxmox, Panelica and HestiaCP migrations are
   the shape to follow).
3. **Deprecate the rest.** `ModuleUsageInterface` is deprecated in 1.x.
   `ModuleServerFormInterface` and `ModuleOptionSourceInterface` follow once
   the built-ins answer on the manifest. Removal is 2.0 work, after a
   deprecation window; nothing is removed in 1.x.
4. **Settle the settings schema producer.** The manifest carries a reference;
   who builds the schema, and how it reaches `ModuleSettings`, is a separate
   decision and does not change the manifest's shape.
5. **Ship a contract test kit for third-party modules.** The phase-1 fixture is
   the seed: a module can prove its manifest matches the legacy behaviour
   before removing the legacy methods.
6. **Move the remaining scopes.** Gateways, registrars and SSL providers adopt
   the same manifest when their storage is settled (the waves in
   [Module migration](../modules-migration.md)). The registrar scope is the
   next one, with HRD and OVH as the first candidates.

## Non-goals

- Removing the existing interfaces in 1.x.
- Forcing any module to migrate.
- Replacing `ModuleSettings` as the settings storage and sanitisation layer.
- Changing any public HTTP API response in 1.x.
- Sandboxing module code; modules remain trusted code.
