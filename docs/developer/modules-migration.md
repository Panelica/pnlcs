# Module migration

The platform supports four combinations at once: built-in/legacy,
built-in/new, discovered/legacy and discovered/new. Migration is a programme,
not a rewrite; business logic is never touched.

## Status

`php artisan module:migration-status` is the source of truth (the same report
is on **Configuration → Module platform** in the admin area). Every shipped
module type with module-specific configuration now declares its fields on the
platform; each migration is a reviewable change of its own:

| Modules | Source | Config | Notes |
|---|---|---|---|
| a private consumer module (not in this repository) | manifest | platform | server + product schemas |
| aapanel, cpanel, directadmin, hestiacp, panelica, plesk, proxmox | core | platform | server schema; server form and usage on the manifest; Proxmox and Panelica also own their product card |
| vultr | core | legacy | config still on legacy `getConfigFields()`; server form and usage declared on the manifest |
| custom, panelicalicense | core | legacy | no module settings of their own; standard credential fields / no schema needed |
| authorize, banktransfer, iyzico, mollie, paypal, razorpay, stripe, tpay | core | platform | gateway schema; settings encrypted in `gateway_settings` |
| domainnameapi, enom, hrd, manual, namecheap, openprovider, ovh, resellerclub | core | platform | registrar schema; settings encrypted in `registrar_settings`; HRD and OVH declare option sources |
| gogetssl | core | platform | ssl schema; settings encrypted in `ssl_module_settings` |

The **Config** column is about configuration fields only. What a module
declares in its manifest is a column of its own, **Manifest declares**: `form`
(the server form), `options` (option lists), `usage` (usage metrics),
`settings` (a settings schema). All eight built-in server modules declare their
server-form profile and `usage` through `UsageProvider` on the manifest.
`settingsSchema` is carried by `ModuleManifest` but is not consumed yet; its
producer is still an open decision (#765).

`getConfigFields()` on some built-ins lists fields the server form never
rendered; their modules read the standard `username`/`password`/`access_hash`
columns. A module with only standard credential fields needs no platform schema
until it gains a setting that is not a standard field; declaring a schema there
would duplicate credentials.

## Waves

| Wave | Modules | Change | Status |
|---|---|---|---|
| W0 | a private consumer module (not in this repository) | platform from day one | done |
| W1 | custom, aapanel, plesk, directadmin, hestiacp, cpanel, vultr | standard fields; no schema needed unless a module-specific setting appears | done where a schema is needed; `custom`, `panelicalicense` and `vultr` stay on the legacy config path |
| W2 | proxmox | server settings and product card | done |
| W3 | panelica | server TLS switch and product card | done |
| W4 | gateways | `gateway` scope, full payment parity before cutover | done — all eight gateways on the schema, in `gateway_settings` |
| W5 | registrars, ssl | `registrar` / `ssl` scope | done — all eight registrars and GoGetSSL |
| W6 | addons, widgets, reports | addon settings and capabilities | not started |
| W7 | built-in modules | adopt the module manifest capability by capability (server-form profile, option sources, usage), after [ADR 0001](adr/0001-module-manifest.md) | manifest, profiles, usage and option sources adopted; `settingsSchema` (#765) and the contract test kit remain |

## Mechanism

- A module declares its fields in `configSchema()`; the platform renders and
  stores them from then on.
- For product settings the platform keeps reading a flat legacy key of the same
  name, with no end date, until
  `php artisan module:migrate-config <name> --apply` copies it into
  `config_options.modules.<name>`.
- There is no shadow or dual mode that runs the legacy and the new path side by
  side; the parity test below is what stands in for it.

A module is not switched to `new` without a parity test: the same fields, the
same validation, the same stored values and the same remote calls.

## Adding a module-specific setting to a built-in

1. Add the field to `configSchema()` for the module type's scope: `server`/`product` for server modules, `gateway` for gateways, `registrar` for registrars, `ssl` for SSL modules.
2. If a hardcoded Blade block renders it, remove that block in the same
   change; the platform renders the declared field.
3. Add a cross-field rule to `validateConfig()` when the schema cannot express
   it.
4. Verify with `module:check`, the module's own tests and the core regression
   suite.
