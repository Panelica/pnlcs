# Add-on executor

The add-on executor is the technical fulfilment layer for **product add-ons**
(`ProductAddon` / `ServiceAddon`). It is separate from `AddonManager` and
`modules/Addons`, which manage panel extensions such as BankPayments or KSeF.

## Stage 1 scope

Stage 1 provides the foundation only:

- database fields and history tables,
- `ServiceAddonModuleInterface`,
- `AddonInstruction`,
- `AddonExecutionService`,
- `ExecuteServiceAddonJob`,
- `pnlcs:addon-executions:process`,
- the guarded `AddonTest` module,
- tests and this document.

Payment listeners, `activateOrderAddons()` integration, cancellation wiring,
admin screens and real server modules are deliberately not part of Stage 1.

## Feature flags

`config/addons.php`:

```php
'fulfillment' => [
    'enabled' => env('ADDONS_FULFILLMENT_ENABLED', false),
    'processing_timeout_minutes' => env('ADDONS_FULFILLMENT_PROCESSING_TIMEOUT', 15),
    'test_module_enabled' => env('ADDONS_TEST_MODULE_ENABLED', false),
],
```

Both default to **off**. The executor checks `enabled` before creating or
executing anything. Disabling it does not change product add-on sales,
invoices, renewals or billing statuses.

The test module requires both `APP_ENV` to be `local` or `testing` and
`ADDONS_TEST_MODULE_ENABLED=true`. It has no `pnlcs.json`, is not registered
in production, and every add-on method checks the guard again.

## Data model

### `product_addons`

`fulfillment_module`, `operation`, `parameter`, `value`, `unit`, `options`
(JSON), `auto_fulfill` (default `false`).

`ProductAddon::fulfillmentConfig()` returns the snapshot shape copied to a
purchased add-on.

### `service_addons`

`fulfillment_config` (JSON snapshot), `fulfillment_status` (default
`not_configured`), `fulfilled_at`, `fulfillment_error`.

The existing `status` remains the billing status. It is never used as proof
that the technical operation succeeded.

### `service_addon_executions`

One row per idempotent instruction. Important fields:

- `action`: `apply` / `remove`,
- `status`: `pending`, `processing`, `completed`, `failed`, `retry`,
  `cancelled`, `manual_required`, `unsupported`,
- `idempotency_key` (unique),
- `claim_token` — protects writes from a worker whose lease was reclaimed,
- snapshot fields (`module`, `operation`, `parameter`, `value`, `unit`),
- `request_payload`, `response_payload`, `result_message`,
- `attempts`, `max_attempts`, `available_at`, timestamps.

### `service_addon_execution_attempts`

One row per attempt, with `attempt_no`, status, request, response, error and
start/finish timestamps. Earlier attempts are never overwritten.

## Module contract

Implement `App\Contracts\ServiceAddonModuleInterface` in addition to the
module's existing `ServerModuleInterface`. `ServerModuleInterface` itself is
unchanged, so modules without add-on support remain compatible.

```php
use App\Contracts\ServiceAddonModuleInterface;
use App\Models\Service;
use App\Support\Addons\AddonInstruction;

class MyModule implements ServerModuleInterface, ServiceAddonModuleInterface
{
    public function addonCapabilities(): array
    {
        return [
            'operations' => ['increment', 'set'],
            'parameters' => [
                'storage_quota' => ['unit' => 'GB', 'min' => 0],
            ],
        ];
    }

    public function validateAddon(Service $service, AddonInstruction $instruction): array
    {
        return ['success' => true, 'message' => 'OK', 'data' => []];
    }

    public function applyAddon(Service $service, AddonInstruction $instruction): array
    {
        // Use $instruction->executionId for external idempotency keys.
        return ['success' => true, 'message' => 'Applied', 'data' => []];
    }

    public function removeAddon(Service $service, AddonInstruction $instruction): array
    {
        return ['success' => true, 'message' => 'Removed', 'data' => []];
    }

    public function getAddonStatus(Service $service, AddonInstruction $instruction): array
    {
        return ['success' => true, 'message' => 'OK', 'data' => []];
    }
}
```

`AddonInstruction` contains the execution id, service add-on id, operation,
parameter, value, unit, options and configuration hash. A remove instruction
also carries `appliedExecutionId`.

### Secrets

Secrets must not be stored in `ProductAddon.options` or `ServiceAddon` snapshots.
The executor recursively rejects these keys, including nested JSON:

`password`, `token`, `secret`, `api_key`, `authorization`, `access_key`,
`private_key`, `credentials`, `client_secret`.

Request payloads, response payloads, result messages and exception logs are
sanitized before storage or logging. Raw exception traces are never stored.

The executor validates the operation and parameter against
`addonCapabilities()` before calling the module.

## Idempotency

Keys:

```text
apply:{service_addon_id}:{sha256(canonical snapshot)}
remove:{service_addon_id}:{applied_execution_id}
```

`idempotency_key` is unique. Retry reuses the same execution. A completed
execution cannot be executed again.

Execution claims are atomic:

```text
pending/retry -> processing
```

Only one worker can claim a row. Module calls are not wrapped in a database
transaction; only the claim and result writes are transactional.

### Claims, leases and stale processing

The claim also writes a random `claim_token`. Every result write must match
that token and `status = processing`; a worker whose lease was taken over
cannot change the execution or its current attempt history.

A `processing` execution older than
`ADDONS_FULFILLMENT_PROCESSING_TIMEOUT` minutes (default 15) is reclaimed by
the scheduler command:

```text
processing -> retry
```

The reclaim clears the token, sets `available_at`, marks the abandoned attempt
as cancelled, and keeps the same execution and idempotency key. The module is
called again with the same `executionId`, so it must return the previous result
instead of applying a second effect.

### Enqueue behaviour

`enqueueApply()` reuses the existing execution for the same idempotency key:

| Existing status | Behaviour |
|---|---|
| `completed` | returned, no dispatch |
| `processing` | returned, no dispatch |
| `pending` | returned, dispatched |
| `retry` | dispatched only when `available_at` is due |
| `failed` | returned, no automatic revival; use `retry()` |
| `cancelled` / `unsupported` / `manual_required` | returned, no dispatch |

### Retry

Retry is managed by `status` and `available_at` in the database and by
`pnlcs:addon-executions:process`, not by Laravel Queue retries alone. The job's
`tries` and `backoff` protect transport failures; module failures use the
stored execution status. The backoff is exponential: 5, 10, 20, 40 minutes.

## Queue

`ExecuteServiceAddonJob` runs after the execution is committed. The scheduler
also runs:

```bash
php artisan pnlcs:addon-executions:process
```

every five minutes. It processes due `pending` and `retry` executions. The
command accepts `--id` for a single execution and `--limit` for a batch.
`MAX_ATTEMPTS` and exponential backoff are stored on the execution row.

## Test module

`modules/Servers/AddonTest/AddonTestModule.php` is intentionally not
discoverable by manifest. It simulates effects in
`service.module_data['addon_test']` and supports:

- `simulate=fail_once` — transient failure, then success,
- `simulate=fail_attempts` — configurable number of transient failures,
- `simulate=fail_permanent` — permanent failure,
- `simulate=manual_required` — safe manual-review result,
- `simulate=refuse_remove` — safe removal refusal,
- `simulate=throw_exception` — sanitized exception/log path,
- `simulate=secret_response` — redaction of response payloads,
- normal `increment`, `set`, `decrement`, `attach`, `detach`.

It never calls a remote server. It is safe only for local/testing and is
guarded by both the environment and `ADDONS_TEST_MODULE_ENABLED`. Outside that
guard it throws `AddonModuleUnavailableException`, which the executor records
as `unsupported` rather than retrying.

## Panelica dedicated IPv4

The Panelica hosting module implements `ServiceAddonModuleInterface` for one
add-on: a single dedicated IPv4 address. Configure the product add-on as:

```text
fulfillment_module = panelica
operation          = increment
parameter          = dedicated_ipv4
value              = 1
unit               = (empty)
auto_fulfill       = on
```

On apply the module reads `GET /v1/ip-addresses/available`, skips IPv6, primary
and already assigned addresses, and patches the service account with
`PATCH /v1/accounts/{id}` and `ip_address_ids` (the existing ids plus the new
one). It records the chosen id under
`service.module_data['dedicated_ipv4']['executions'][execution_id]` before the
remote write, so a retry reuses the same address instead of allocating another.

On removal the module only unassigns the address recorded for the applied
execution. It refuses to remove the primary address or an address assigned to
another account, leaving those for manual review. It never deletes the IP
resource itself.

## Example executor use

```php
$executor = app(\App\Services\Addons\AddonExecutionService::class);

$execution = $executor->enqueueApply($serviceAddon, 'manual');
$executor->execute($execution);

// Later, after a completed apply:
$removal = $executor->enqueueRemoval($serviceAddon, 'cancelled');
$executor->execute($removal);
```

`enqueueApply()` and `enqueueRemoval()` return `null` when fulfilment is
disabled, the add-on has no snapshot, or a removal has no completed apply.
When the feature flag is off, `enqueueApply()` creates nothing and no job is
dispatched. Existing pending/retry rows are left untouched. A cancellation of
an already applied add-on still records a pending removal, but that removal is
not executed until the flag is enabled again. The kill switch therefore stops
remote work without losing the cleanup request.

## Not included in Stage 1

- `InvoicePaid` listener,
- `OrderService::activateOrderAddons()` integration,
- `AddonService::cancel()` integration,
- admin configuration and execution screens,
- real Proxmox, Panelica or Mail integrations,
- fixed-term expiry scheduling.

## Stage 2 integration

Stage 2 connects the executor to the existing product add-on lifecycle without
changing billing statuses:

- `AddonService::attachToService()` and `draftForService()` copy
  `ProductAddon::fulfillmentConfig()` into `service_addons.fulfillment_config`.
  Existing add-on instances are not backfilled.
- `FulfillAddonsOnPaymentListener` runs after the order and renewal listeners
  on `InvoicePaid`. It queues fulfilment only for active add-ons on active
  services, with automatic fulfilment enabled, and skips an add-on whose apply
  already completed.
- `FulfillAddonsOnServiceActivatedListener` handles the case where a service
  was still pending when the add-on became active.
- `OrderService::activateOrderAddons()` also calls
  `enqueueAutomatic()` after activation, but only a paid invoice can queue work.
- `AddonService::delete()` refuses to delete an add-on whose apply completed
  or is still in flight until cancellation and technical removal finish. This
  preserves the only link needed for a later `removeAddon()`.
- `AddonService::cancel()` keeps billing cancellation independent from the
  technical result. A completed apply queues one idempotent `remove`; a cancel
  that arrives while the apply is processing is detected by the executor and
  queues removal after the apply, and stale recovery does the same if the
  worker died. A module refusal becomes `manual_required`; a service that is
  already terminated does not queue per-add-on removal.
- `suspend()` and `resume()` remain billing-only. They never call
  `applyAddon()` again.
- The admin screen is `Configuration → Product Addons → Executions`, with
  status/module/search filters, attempt history and idempotent retry.
- The service add-on table shows billing status and technical fulfilment status
  separately.

Renewal payments extend the billing period. They do not re-run `applyAddon()`
when the first apply is already completed. A retry remains a deliberate action
through `retry()` or the execution screen.
