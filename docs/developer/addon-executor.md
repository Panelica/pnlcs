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
- `simulate=fail_permanent` — permanent failure,
- `simulate=refuse_remove` — safe removal refusal,
- normal `increment`, `set`, `decrement`, `attach`, `detach`.

It never calls a remote server. It is safe only for local/testing and is
guarded by both the environment and `ADDONS_TEST_MODULE_ENABLED`.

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

## Not included in Stage 1

- `InvoicePaid` listener,
- `OrderService::activateOrderAddons()` integration,
- `AddonService::cancel()` integration,
- admin configuration and execution screens,
- real Proxmox, Panelica or Mail integrations,
- fixed-term expiry scheduling.
