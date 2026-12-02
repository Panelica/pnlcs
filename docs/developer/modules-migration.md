# Module migration

The platform supports four combinations at once: built-in/legacy,
built-in/new, discovered/legacy and discovered/new. Migration is a programme,
not a rewrite; business logic is never touched.

## Status

`php artisan module:migration-status` is the source of truth (the same report
is on **Configuration → Module platform** in the admin area). At the time of
writing the platform is shipped and the built-in modules still use their legacy
path; each migration is a reviewable change of its own:

| Module | Source | Config | Notes |
|---|---|---|---|
| a private consumer module (not in this repository) | manifest | platform | server + product schemas |
| proxmox | core | legacy | server settings and product card follow in their own change |
| panelica | core | legacy | server TLS switch and product card follow in their own change |
| hestiacp | core | platform | standard credential fields, declared on the platform |
| cpanel, plesk, directadmin, aapanel, vultr, custom, panelicalicense | core | legacy | their surface is the standard credential fields |
| gateways, registrars, ssl | core | legacy | separate scopes, later waves |

`getConfigFields()` on several built-ins lists fields the server form never
rendered; their modules read the standard `username`/`password`/`access_hash`
columns. Those modules need no platform schema until they gain a setting that
is not a standard field. Declaring a schema there would duplicate credentials,
so it is deliberately not done.

## Waves

| Wave | Modules | Change |
|---|---|---|
| W0 | a private consumer module (not in this repository) | platform from day one |
| W1 | custom, aapanel, plesk, directadmin, hestiacp, cpanel, vultr | standard fields; no schema needed unless a module-specific setting appears |
| W2 | proxmox | server settings and product card |
| W3 | panelica | server TLS switch and product card |
| W4 | gateways | `gateway` scope, full payment parity before cutover |
| W5 | registrars, ssl | `registrar` / `ssl` scope |
| W6 | addons, widgets, reports | addon settings and capabilities |

## Mechanism

Per module: `legacy → shadow → dual → new → legacy removed`.

- `shadow` renders both variants and compares them while using legacy.
- `dual` writes both stores.
- After cutover, the platform reads legacy values as a fallback for two minor
  releases.
- `php artisan module:migrate-config <name> --apply` copies legacy product
  values into `config_options.modules.<name>`.

A module is not switched to `new` without a parity test: the same fields, the
same validation, the same stored values and the same remote calls.

## Adding a module-specific setting to a built-in

1. Add the field to `configSchema('server')` or `configSchema('product')`.
2. If a hardcoded Blade block renders it, remove that block in the same
   change; the platform renders the declared field.
3. Add a cross-field rule to `validateConfig()` when the schema cannot express
   it.
4. Verify with `module:check`, the module's own tests and the core regression
   suite.
