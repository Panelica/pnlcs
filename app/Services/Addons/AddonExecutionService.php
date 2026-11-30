<?php

namespace App\Services\Addons;

use App\Contracts\ServiceAddonModuleInterface;
use App\Enums\AddonExecutionAction;
use App\Enums\AddonExecutionStatus;
use App\Enums\AddonOperation;
use App\Exceptions\AddonModuleUnavailableException;
use App\Jobs\ExecuteServiceAddonJob;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\ServiceAddonExecution;
use App\Models\ServiceAddonExecutionAttempt;
use App\Services\ProvisioningService;
use App\Support\Addons\AddonInstruction;
use App\Support\Addons\AddonPayloadSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class AddonExecutionService
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly AddonPayloadSanitizer $sanitizer,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('addons.fulfillment.enabled', false);
    }

    public function enqueueApply(ServiceAddon $addon, string $reason = 'manual', ?Invoice $invoice = null): ?ServiceAddonExecution
    {
        if (! $this->enabled()) {
            return null;
        }

        $config = $this->configuration($addon);
        if ($config === null) {
            return null;
        }

        $this->assertNoSecrets($config);

        return $this->enqueue($addon, AddonExecutionAction::Apply, $config, $reason, $invoice);
    }

    /**
     * Queue the first technical application only when the add-on is active on
     * an active service, opted into automatic fulfilment and has not already
     * been applied. Renewal payments therefore never re-apply the effect.
     */
    public function enqueueAutomatic(ServiceAddon $addon, string $reason = 'payment', ?Invoice $invoice = null): ?ServiceAddonExecution
    {
        if (! $this->enabled() || ! $addon->isActive()) {
            return null;
        }

        $config = $this->configuration($addon);
        if ($config === null || ! ($config['auto_fulfill'] ?? false)) {
            return null;
        }

        if ($addon->latestCompletedApply()->exists()) {
            return null;
        }

        $service = $addon->service;
        if (! $service || strtolower((string) $service->status) !== 'active') {
            return null;
        }

        if (! $invoice || strtolower((string) $invoice->status) !== 'paid') {
            return null;
        }

        return $this->enqueueApply($addon, $reason, $invoice);
    }

    public function enqueueRemoval(
        ServiceAddon $addon,
        string $reason = 'cancelled',
        ?ServiceAddonExecution $appliedExecution = null
    ): ?ServiceAddonExecution {
        $applied = $appliedExecution ?? ServiceAddonExecution::query()
            ->where('service_addon_id', $addon->id)
            ->where('action', AddonExecutionAction::Apply->value)
            ->where('status', AddonExecutionStatus::Completed->value)
            ->latest('id')
            ->first();

        if (! $applied) {
            return null;
        }

        $config = data_get($applied->request_payload, 'configuration');
        if (! is_array($config)) {
            $config = $this->configuration($addon);
        }

        if ($config === null || ! is_array($config)) {
            return null;
        }

        $this->assertNoSecrets($config);

        return $this->enqueue($addon, AddonExecutionAction::Remove, $config, $reason, null, $applied->id);
    }

    public function execute(ServiceAddonExecution $execution): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $claimToken = Str::random(64);

        $claimed = ServiceAddonExecution::query()
            ->whereKey($execution->id)
            ->whereIn('status', [AddonExecutionStatus::Pending->value, AddonExecutionStatus::Retry->value])
            ->update([
                'status' => AddonExecutionStatus::Processing->value,
                'claim_token' => $claimToken,
                'started_at' => now(),
                'finished_at' => null,
                'attempts' => DB::raw('attempts + 1'),
            ]);

        if ($claimed === 0) {
            return false;
        }

        $execution->refresh();
        $attempt = ServiceAddonExecutionAttempt::create([
            'execution_id' => $execution->id,
            'attempt_no' => $execution->attempts,
            'status' => AddonExecutionStatus::Processing->value,
            'request_payload' => $execution->request_payload,
            'started_at' => now(),
        ]);

        try {
            $addon = $execution->serviceAddon;
            $service = $execution->service;

            if (! $addon || ! $service) {
                return $this->finish($execution, AddonExecutionStatus::Failed, null, __('addons.executor.service_or_addon_missing'), null, $attempt, $claimToken);
            }

            $problem = $this->validateExecution($execution, $addon, $service);
            if ($problem !== null) {
                return $this->finish($execution, $problem['status'], null, $problem['message'], null, $attempt, $claimToken);
            }

            $module = $this->provisioning->resolveModule($service);

            if (! $module instanceof ServiceAddonModuleInterface) {
                return $this->finish(
                    $execution,
                    AddonExecutionStatus::Unsupported,
                    null,
                    __('addons.executor.module_not_supported'),
                    null,
                    $attempt,
                    $claimToken
                );
            }

            $config = data_get($execution->request_payload, 'configuration');
            if (! is_array($config)) {
                $config = $this->configuration($addon);
            }

            if ($config === null || ! is_array($config)) {
                return $this->finish($execution, AddonExecutionStatus::Failed, null, __('addons.executor.configuration_missing'), null, $attempt, $claimToken);
            }

            // The add-on names the module it was written for. On a service
            // run by another module the same operation and parameter can mean
            // something else, so it is not sent there.
            $expected = strtolower(trim((string) ($config['module'] ?? '')));
            $actual = strtolower(trim((string) ($service->server?->type ?? $service->product?->server_type ?? '')));

            if ($expected !== '' && $expected !== $actual) {
                return $this->finish(
                    $execution,
                    AddonExecutionStatus::Unsupported,
                    null,
                    __('addons.executor.module_mismatch', ['expected' => $expected, 'actual' => $actual !== '' ? $actual : '-']),
                    null,
                    $attempt,
                    $claimToken
                );
            }

            $this->assertNoSecrets($config);

            $problem = $this->validateCapabilities($module, $config);
            if ($problem !== null) {
                return $this->finish($execution, $problem['status'], null, $problem['message'], null, $attempt, $claimToken);
            }

            $instruction = $this->instruction($execution, $addon, $config);
            $validation = $module->validateAddon($service, $instruction);

            if (! ($validation['success'] ?? false)) {
                return $this->finish(
                    $execution,
                    AddonExecutionStatus::Failed,
                    $validation,
                    (string) ($validation['message'] ?? __('addons.executor.validation_failed')),
                    null,
                    $attempt,
                    $claimToken
                );
            }

            $result = $execution->action === AddonExecutionAction::Remove
                ? $module->removeAddon($service, $instruction)
                : $module->applyAddon($service, $instruction);

            if (! ($result['success'] ?? false)) {
                $manual = (bool) data_get($result, 'data.manual_required', false);
                $retryable = (bool) data_get($result, 'data.retryable', true);

                if ($manual) {
                    return $this->finish(
                        $execution,
                        AddonExecutionStatus::ManualRequired,
                        $result,
                        (string) ($result['message'] ?? __('addons.executor.manual_required')),
                        null,
                        $attempt,
                        $claimToken
                    );
                }

                $status = $retryable && $execution->attempts < $execution->max_attempts
                    ? AddonExecutionStatus::Retry
                    : AddonExecutionStatus::Failed;

                return $this->finish(
                    $execution,
                    $status,
                    $result,
                    (string) ($result['message'] ?? __('addons.executor.operation_failed')),
                    $status === AddonExecutionStatus::Retry ? $this->nextAttemptAt($execution) : null,
                    $attempt,
                    $claimToken
                );
            }

            $completed = $this->finish($execution, AddonExecutionStatus::Completed, $result, (string) ($result['message'] ?? ''), null, $attempt, $claimToken);

            if ($completed && $execution->action === AddonExecutionAction::Apply) {
                $addon->refresh();
                if (in_array(strtolower((string) $addon->status), ['cancelled', 'terminated', 'fraud'], true)) {
                    try {
                        $this->enqueueRemoval($addon, 'cancelled_after_apply');
                    } catch (Throwable $e) {
                        Log::warning('AddonExecutionService: could not queue removal after cancellation', [
                            'execution_id' => $execution->id,
                            'service_addon_id' => $addon->id,
                            'exception' => $e::class,
                            'error' => $this->sanitizer->sanitizeText($e->getMessage()),
                        ]);
                    }
                }
            }

            return $completed;
        } catch (AddonModuleUnavailableException $e) {
            return $this->finish(
                $execution,
                AddonExecutionStatus::Unsupported,
                null,
                $this->sanitizer->sanitizeText($e->getMessage()),
                null,
                $attempt,
                $claimToken
            );
        } catch (Throwable $e) {
            Log::error('AddonExecutionService::execute failed', [
                'execution_id' => $execution->id,
                'service_addon_id' => $execution->service_addon_id,
                'exception' => $e::class,
                'error' => $this->sanitizer->sanitizeText($e->getMessage()),
            ]);

            $status = $execution->attempts < $execution->max_attempts
                ? AddonExecutionStatus::Retry
                : AddonExecutionStatus::Failed;

            return $this->finish(
                $execution,
                $status,
                null,
                $this->sanitizer->sanitizeText($e->getMessage()),
                $status === AddonExecutionStatus::Retry ? $this->nextAttemptAt($execution) : null,
                $attempt,
                $claimToken
            );
        }
    }

    public function retry(ServiceAddonExecution $execution): bool
    {
        if (! $this->enabled() || in_array($execution->status, [
            AddonExecutionStatus::Completed,
            AddonExecutionStatus::Processing,
            AddonExecutionStatus::Cancelled,
        ], true)) {
            return false;
        }

        $execution->forceFill([
            'status' => AddonExecutionStatus::Retry,
            'claim_token' => null,
            'available_at' => now(),
            'finished_at' => null,
            'result_message' => null,
        ])->save();

        return $this->execute($execution->fresh());
    }

    /**
     * Reclaim executions whose worker died after claiming them. The old
     * worker cannot write its result because every finish is tied to the
     * claim token it received.
     */
    public function reclaimStale(int $limit = 25): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $timeout = max(1, (int) config('addons.fulfillment.processing_timeout_minutes', 15));
        $cutoff = now()->subMinutes($timeout);
        $reclaimed = 0;

        $executions = ServiceAddonExecution::query()
            ->where('status', AddonExecutionStatus::Processing->value)
            ->where('started_at', '<=', $cutoff)
            ->limit(max(1, $limit))
            ->get();

        foreach ($executions as $execution) {
            $token = $execution->claim_token;

            $updated = ServiceAddonExecution::query()
                ->whereKey($execution->id)
                ->where('status', AddonExecutionStatus::Processing->value)
                ->where('started_at', '<=', $cutoff)
                ->where('claim_token', $token)
                ->update([
                    'status' => AddonExecutionStatus::Retry->value,
                    'claim_token' => null,
                    'available_at' => now(),
                    'finished_at' => null,
                    'result_message' => __('addons.executor.lease_expired'),
                ]);

            if ($updated === 0) {
                continue;
            }

            ServiceAddonExecutionAttempt::query()
                ->where('execution_id', $execution->id)
                ->where('status', AddonExecutionStatus::Processing->value)
                ->update([
                    'status' => AddonExecutionStatus::Cancelled->value,
                    'error' => __('addons.executor.lease_expired'),
                    'finished_at' => now(),
                ]);

            if ($execution->action === AddonExecutionAction::Apply) {
                $addon = $execution->serviceAddon;

                if ($addon && in_array(strtolower((string) $addon->status), ['cancelled', 'terminated', 'fraud'], true)) {
                    try {
                        $this->enqueueRemoval($addon, 'cancelled_after_stale', $execution->fresh());
                    } catch (Throwable $e) {
                        Log::warning('AddonExecutionService: could not queue removal after stale cancellation', [
                            'execution_id' => $execution->id,
                            'service_addon_id' => $addon->id,
                            'exception' => $e::class,
                            'error' => $this->sanitizer->sanitizeText($e->getMessage()),
                        ]);
                    }
                }
            }

            $reclaimed++;
        }

        return $reclaimed;
    }

    private function enqueue(
        ServiceAddon $addon,
        AddonExecutionAction $action,
        array $config,
        string $reason,
        ?Invoice $invoice = null,
        ?int $appliedExecutionId = null
    ): ServiceAddonExecution {
        $hash = $this->configurationHash($config);
        $key = $action === AddonExecutionAction::Remove
            ? 'remove:'.$addon->id.':'.($appliedExecutionId ?? 'unknown')
            : 'apply:'.$addon->id.':'.$hash;

        $execution = ServiceAddonExecution::firstOrCreate(
            ['idempotency_key' => $key],
            [
                'service_addon_id' => $addon->id,
                'service_id' => $addon->service_id,
                'client_id' => $addon->client_id,
                'source_invoice_id' => $invoice?->id,
                'action' => $action,
                'status' => AddonExecutionStatus::Pending,
                'module' => $config['module'] ?? null,
                'operation' => $config['operation'] ?? null,
                'parameter' => $config['parameter'] ?? null,
                'value' => isset($config['value']) ? (string) $config['value'] : null,
                'unit' => $config['unit'] ?? null,
                'request_payload' => $this->sanitizer->sanitize([
                    'reason' => $reason,
                    'configuration' => $config,
                    'configuration_hash' => $hash,
                    'applied_execution_id' => $appliedExecutionId,
                ]),
                'max_attempts' => self::MAX_ATTEMPTS,
            ]
        );

        $this->dispatchIfDue($execution);

        return $execution;
    }

    private function dispatchIfDue(ServiceAddonExecution $execution): void
    {
        if (! $this->enabled()) {
            return;
        }

        if (! in_array($execution->status, [AddonExecutionStatus::Pending, AddonExecutionStatus::Retry], true)) {
            return;
        }

        if ($execution->status === AddonExecutionStatus::Retry
            && $execution->available_at !== null
            && $execution->available_at->isFuture()) {
            return;
        }

        DB::afterCommit(fn () => ExecuteServiceAddonJob::dispatch($execution->id));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function configuration(ServiceAddon $addon): ?array
    {
        $config = $addon->fulfillment_config;

        if (! is_array($config)) {
            return null;
        }

        if (trim((string) ($config['operation'] ?? '')) === ''
            || trim((string) ($config['parameter'] ?? '')) === '') {
            return null;
        }

        return $config;
    }

    private function assertNoSecrets(array $config): void
    {
        if ($this->sanitizer->containsSensitiveKeys($config)) {
            throw new InvalidArgumentException(__('addons.executor.secret_not_allowed'));
        }
    }

    /**
     * @return array{status: AddonExecutionStatus, message: string}|null
     */
    private function validateExecution(ServiceAddonExecution $execution, ServiceAddon $addon, Service $service): ?array
    {
        if ((int) $addon->service_id !== (int) $service->id) {
            return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.invalid_service')];
        }

        if ((int) $addon->client_id !== (int) $service->client_id
            || (int) $execution->client_id !== (int) $addon->client_id) {
            return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.invalid_owner')];
        }

        if ($execution->action === AddonExecutionAction::Apply) {
            if (strtolower((string) $service->status) !== 'active' || ! $addon->isActive()) {
                return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.not_active')];
            }
        } elseif (in_array(strtolower((string) $service->status), ['terminated', 'fraud'], true)) {
            return ['status' => AddonExecutionStatus::Cancelled, 'message' => __('addons.executor.service_ended')];
        }

        return null;
    }

    /**
     * @return array{status: AddonExecutionStatus, message: string}|null
     */
    private function validateCapabilities(ServiceAddonModuleInterface $module, array $config): ?array
    {
        $operation = AddonOperation::tryFrom((string) ($config['operation'] ?? ''));
        if (! $operation) {
            return ['status' => AddonExecutionStatus::Unsupported, 'message' => __('addons.executor.unsupported_operation')];
        }

        $capabilities = $module->addonCapabilities();
        $operations = $capabilities['operations'] ?? [];

        if (! in_array($operation->value, $operations, true)) {
            return ['status' => AddonExecutionStatus::Unsupported, 'message' => __('addons.executor.unsupported_operation')];
        }

        $parameter = (string) ($config['parameter'] ?? '');
        $parameters = $capabilities['parameters'] ?? [];

        if (! array_key_exists($parameter, $parameters)) {
            return ['status' => AddonExecutionStatus::Unsupported, 'message' => __('addons.executor.unsupported_parameter')];
        }

        $definition = $parameters[$parameter];
        $expectedUnit = $definition['unit'] ?? null;

        if ($expectedUnit !== null && $expectedUnit !== '' && $expectedUnit !== ($config['unit'] ?? null)) {
            return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.invalid_unit')];
        }

        if ($operation->usesNumericValue()) {
            if (! is_numeric($config['value'] ?? null)) {
                return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.invalid_value')];
            }

            $value = (float) $config['value'];

            if (isset($definition['min']) && $value < (float) $definition['min']) {
                return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.value_below_minimum')];
            }

            if (isset($definition['max']) && $value > (float) $definition['max']) {
                return ['status' => AddonExecutionStatus::Failed, 'message' => __('addons.executor.value_above_maximum')];
            }
        }

        return null;
    }

    private function instruction(ServiceAddonExecution $execution, ServiceAddon $addon, array $config): AddonInstruction
    {
        return new AddonInstruction(
            executionId: $execution->id,
            serviceAddonId: $addon->id,
            operation: (string) $execution->operation,
            parameter: (string) $execution->parameter,
            value: $config['value'] ?? null,
            unit: $execution->unit,
            options: is_array($config['options'] ?? null) ? $config['options'] : [],
            configurationHash: (string) data_get($execution->request_payload, 'configuration_hash', ''),
            appliedExecutionId: data_get($execution->request_payload, 'applied_execution_id'),
        );
    }

    private function finish(
        ServiceAddonExecution $execution,
        AddonExecutionStatus $status,
        ?array $result,
        string $message,
        ?\DateTimeInterface $availableAt = null,
        ?ServiceAddonExecutionAttempt $attempt = null,
        ?string $claimToken = null
    ): bool {
        $terminal = $status->isFinished();
        $cleanMessage = $this->sanitizer->sanitizeText($message);
        $cleanData = $this->sanitizer->sanitize($result['data'] ?? []);
        $error = $status === AddonExecutionStatus::Completed ? null : $cleanMessage;

        $written = DB::transaction(function () use ($execution, $status, $cleanData, $cleanMessage, $availableAt, $attempt, $claimToken, $terminal, $error): bool {
            $updated = ServiceAddonExecution::query()
                ->whereKey($execution->id)
                ->where('status', AddonExecutionStatus::Processing->value)
                ->where('claim_token', $claimToken)
                ->update([
                    'status' => $status->value,
                    'claim_token' => $status === AddonExecutionStatus::Processing ? $claimToken : null,
                    'response_payload' => $cleanData,
                    'result_message' => $cleanMessage,
                    'available_at' => $availableAt,
                    'finished_at' => $terminal ? now() : null,
                ]);

            if ($updated === 0) {
                if ($attempt) {
                    $attempt->forceFill([
                        'status' => AddonExecutionStatus::Cancelled,
                        'error' => __('addons.executor.claim_superseded'),
                        'finished_at' => now(),
                    ])->save();
                }

                return false;
            }

            $execution->refresh();

            if ($attempt) {
                $attempt->forceFill([
                    'status' => $status,
                    'response_payload' => $cleanData,
                    'error' => $error,
                    'finished_at' => now(),
                ])->save();
            }

            $addon = $execution->serviceAddon;

            if ($addon) {
                $addon->forceFill([
                    'fulfillment_status' => $status === AddonExecutionStatus::Completed && $execution->action === AddonExecutionAction::Remove
                        ? AddonExecutionStatus::Cancelled
                        : $status,
                    'fulfilled_at' => $status === AddonExecutionStatus::Completed ? now() : $addon->fulfilled_at,
                    'fulfillment_error' => $error,
                ])->save();
            }

            return true;
        });

        return $written && $status === AddonExecutionStatus::Completed;
    }

    private function nextAttemptAt(ServiceAddonExecution $execution): \DateTimeInterface
    {
        return now()->addMinutes(5 * (2 ** max(0, $execution->attempts - 1)));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function configurationHash(array $config): string
    {
        $normalized = [
            'module' => $config['module'] ?? null,
            'operation' => $config['operation'] ?? null,
            'parameter' => $config['parameter'] ?? null,
            'value' => $config['value'] ?? null,
            'unit' => $config['unit'] ?? null,
            'options' => $config['options'] ?? [],
        ];

        $this->sortRecursive($normalized);

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function sortRecursive(array &$value): void
    {
        ksort($value);

        foreach ($value as &$child) {
            if (is_array($child)) {
                $this->sortRecursive($child);
            }
        }
    }
}
