<?php

namespace App\Services\Addons;

use App\Contracts\ServiceAddonModuleInterface;
use App\Enums\AddonExecutionAction;
use App\Enums\AddonExecutionStatus;
use App\Enums\AddonOperation;
use App\Jobs\ExecuteServiceAddonJob;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\ServiceAddonExecution;
use App\Models\ServiceAddonExecutionAttempt;
use App\Services\ProvisioningService;
use App\Support\Addons\AddonInstruction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AddonExecutionService
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly ProvisioningService $provisioning) {}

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

        return $this->enqueue($addon, AddonExecutionAction::Apply, $config, $reason, $invoice);
    }

    public function enqueueRemoval(ServiceAddon $addon, string $reason = 'cancelled'): ?ServiceAddonExecution
    {
        if (! $this->enabled()) {
            return null;
        }

        $applied = ServiceAddonExecution::query()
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

        return $this->enqueue(
            $addon,
            AddonExecutionAction::Remove,
            $config,
            $reason,
            null,
            $applied->id
        );
    }

    public function execute(ServiceAddonExecution $execution): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $claimed = ServiceAddonExecution::query()
            ->whereKey($execution->id)
            ->whereIn('status', [AddonExecutionStatus::Pending->value, AddonExecutionStatus::Retry->value])
            ->update([
                'status' => AddonExecutionStatus::Processing->value,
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
                return $this->finish($execution, AddonExecutionStatus::Failed, null, __('addons.executor.service_or_addon_missing'), null, $attempt);
            }

            $problem = $this->validateExecution($execution, $addon, $service);
            if ($problem !== null) {
                return $this->finish($execution, $problem['status'], null, $problem['message'], null, $attempt);
            }

            $module = $this->provisioning->resolveModule($service);

            if (! $module instanceof ServiceAddonModuleInterface) {
                return $this->finish(
                    $execution,
                    AddonExecutionStatus::Unsupported,
                    null,
                    __('addons.executor.module_not_supported'),
                    null,
                    $attempt
                );
            }

            $config = data_get($execution->request_payload, 'configuration');
            if (! is_array($config)) {
                $config = $this->configuration($addon);
            }

            if ($config === null || ! is_array($config)) {
                return $this->finish($execution, AddonExecutionStatus::Failed, null, __('addons.executor.configuration_missing'), null, $attempt);
            }

            $problem = $this->validateCapabilities($module, $config);
            if ($problem !== null) {
                return $this->finish($execution, $problem['status'], null, $problem['message'], null, $attempt);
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
                    $attempt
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
                        $attempt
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
                    $status === AddonExecutionStatus::Retry ? now()->addMinutes(5 * (2 ** max(0, $execution->attempts - 1))) : null,
                    $attempt
                );
            }

            return $this->finish($execution, AddonExecutionStatus::Completed, $result, (string) ($result['message'] ?? ''), null, $attempt);
        } catch (Throwable $e) {
            Log::error('AddonExecutionService::execute failed', [
                'execution_id' => $execution->id,
                'service_addon_id' => $execution->service_addon_id,
                'error' => $e->getMessage(),
            ]);

            $status = $execution->attempts < $execution->max_attempts
                ? AddonExecutionStatus::Retry
                : AddonExecutionStatus::Failed;
            $availableAt = $status === AddonExecutionStatus::Retry
                ? now()->addMinutes(5 * (2 ** max(0, $execution->attempts - 1)))
                : null;

            return $this->finish($execution, $status, null, $e->getMessage(), $availableAt, $attempt);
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
            'available_at' => now(),
            'finished_at' => null,
            'result_message' => null,
        ])->save();

        return $this->execute($execution->fresh());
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
                'request_payload' => [
                    'reason' => $reason,
                    'configuration' => $config,
                    'configuration_hash' => $hash,
                    'applied_execution_id' => $appliedExecutionId,
                ],
                'max_attempts' => self::MAX_ATTEMPTS,
            ]
        );

        if (in_array($execution->status, [AddonExecutionStatus::Pending, AddonExecutionStatus::Retry], true)) {
            DB::afterCommit(fn () => ExecuteServiceAddonJob::dispatch($execution->id));
        }

        return $execution;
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
        ?ServiceAddonExecutionAttempt $attempt = null
    ): bool {
        $terminal = $status->isFinished();
        $error = $status === AddonExecutionStatus::Completed ? null : $message;

        DB::transaction(function () use ($execution, $status, $result, $message, $availableAt, $attempt, $terminal, $error): void {
            $execution->forceFill([
                'status' => $status,
                'response_payload' => $result['data'] ?? [],
                'result_message' => $message,
                'available_at' => $availableAt,
                'finished_at' => $terminal ? now() : null,
            ])->save();

            if ($attempt) {
                $attempt->forceFill([
                    'status' => $status,
                    'response_payload' => $result['data'] ?? [],
                    'error' => $error,
                    'finished_at' => now(),
                ])->save();
            }

            if ($execution->serviceAddon) {
                $execution->serviceAddon->forceFill([
                    'fulfillment_status' => $status === AddonExecutionStatus::Completed && $execution->action === AddonExecutionAction::Remove
                        ? AddonExecutionStatus::Cancelled
                        : $status,
                    'fulfilled_at' => $status === AddonExecutionStatus::Completed ? now() : $execution->serviceAddon->fulfilled_at,
                    'fulfillment_error' => $error,
                ])->save();
            }
        });

        return $status === AddonExecutionStatus::Completed;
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
