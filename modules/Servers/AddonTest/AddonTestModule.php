<?php

namespace Modules\Servers\AddonTest;

use App\Contracts\ServerModuleInterface;
use App\Contracts\ServiceAddonModuleInterface;
use App\Exceptions\AddonModuleUnavailableException;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Services\AddonService;
use App\Support\Addons\AddonInstruction;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Test-only server module for the Addon Executor foundation.
 *
 * It has no manifest, is registered only in local/testing, and refuses to run
 * unless ADDONS_TEST_MODULE_ENABLED is on. It never calls a remote service.
 */
class AddonTestModule implements ServerModuleInterface, ServiceAddonModuleInterface
{
    public function getModuleName(): string
    {
        return 'addon_test';
    }

    public function addonCapabilities(): array
    {
        $this->assertAvailable();

        return [
            'operations' => ['increment', 'decrement', 'set', 'attach', 'detach'],
            'parameters' => [
                'storage_quota' => ['unit' => 'GB', 'min' => 0],
                'extra_feature' => ['unit' => null],
            ],
        ];
    }

    public function validateAddon(Service $service, AddonInstruction $instruction): array
    {
        $this->assertAvailable();

        if (! in_array($instruction->operation, $this->addonCapabilities()['operations'], true)) {
            return $this->result(false, 'Unsupported test operation');
        }

        if (! is_numeric($instruction->value) && in_array($instruction->operation, ['increment', 'decrement', 'set'], true)) {
            return $this->result(false, 'A numeric value is required');
        }

        return $this->result(true, 'Test add-on can be applied');
    }

    public function applyAddon(Service $service, AddonInstruction $instruction): array
    {
        $this->assertAvailable();

        $data = $this->data($service);
        if (isset($data['executions'][$instruction->executionId])) {
            return $this->result(true, 'Test add-on already applied', [
                'idempotent' => true,
                'execution' => $data['executions'][$instruction->executionId],
            ]);
        }

        $simulate = (string) ($instruction->options['simulate'] ?? '');

        if ($simulate === 'fail_permanent') {
            return $this->result(false, 'Simulated permanent failure', ['retryable' => false]);
        }

        if ($simulate === 'fail_once') {
            $key = 'addon_test:fail_once:'.$instruction->executionId;
            if (! Cache::get($key)) {
                Cache::put($key, true, 3600);

                return $this->result(false, 'Simulated transient failure', ['retryable' => true]);
            }
        }

        if ($simulate === 'fail_attempts') {
            $key = 'addon_test:fail_attempts:'.$instruction->executionId;
            $attempt = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $attempt, 3600);

            if ($attempt <= (int) ($instruction->options['fail_attempts'] ?? 1)) {
                return $this->result(false, 'Simulated transient failure '.$attempt, ['retryable' => true]);
            }
        }

        if ($simulate === 'throw_exception') {
            throw new RuntimeException('token=super-secret-token');
        }

        if ($simulate === 'secret_response') {
            return $this->result(true, 'Completed with token=super-secret-token', [
                'token' => 'super-secret-token',
                'nested' => ['password' => 'nested-secret'],
            ]);
        }

        if ($simulate === 'cancel_during_apply') {
            $serviceAddon = ServiceAddon::where('service_id', $service->id)->where('status', 'active')->first();
            if ($serviceAddon) {
                app(AddonService::class)->cancel($serviceAddon);
            }
        }

        if ($simulate === 'manual_required') {
            return $this->result(false, 'Simulated manual review required', ['manual_required' => true]);
        }

        if ($instruction->operation === 'decrement' && (float) $instruction->value > (float) ($data['state'][$instruction->parameter] ?? 0)) {
            return $this->result(false, 'Refusing to reduce below the current test value', ['retryable' => false]);
        }

        $previous = $data['state'][$instruction->parameter] ?? null;
        $current = $this->nextValue($instruction, $previous);

        $data['state'][$instruction->parameter] = $current;
        $data['executions'][$instruction->executionId] = [
            'action' => 'apply',
            'operation' => $instruction->operation,
            'parameter' => $instruction->parameter,
            'value' => $instruction->value,
            'unit' => $instruction->unit,
            'previous' => $previous,
            'current' => $current,
            'at' => now()->toIso8601String(),
        ];

        $service->forceFill(['module_data' => $this->withData($service, $data)])->save();

        return $this->result(true, 'Test add-on applied', [
            'previous' => $previous,
            'current' => $current,
        ]);
    }

    public function removeAddon(Service $service, AddonInstruction $instruction): array
    {
        $this->assertAvailable();

        $data = $this->data($service);
        $applied = $data['executions'][$instruction->appliedExecutionId ?? $instruction->executionId] ?? null;

        if (! $applied) {
            return $this->result(true, 'Test add-on was not applied', ['idempotent' => true]);
        }

        $simulate = (string) ($instruction->options['simulate'] ?? '');
        if ($simulate === 'refuse_remove' || ! empty($applied['refuse_remove'])) {
            return $this->result(false, 'Simulated refusal to remove the add-on', ['manual_required' => true]);
        }

        $parameter = (string) $applied['parameter'];
        $previous = $applied['previous'] ?? null;

        if ($previous === null) {
            unset($data['state'][$parameter]);
        } else {
            $data['state'][$parameter] = $previous;
        }

        $applied['action'] = 'remove';
        $applied['removed_at'] = now()->toIso8601String();
        $data['executions'][$instruction->executionId] = $applied;

        $service->forceFill(['module_data' => $this->withData($service, $data)])->save();

        return $this->result(true, 'Test add-on removed', ['previous' => $previous]);
    }

    public function getAddonStatus(Service $service, AddonInstruction $instruction): array
    {
        $this->assertAvailable();

        $data = $this->data($service);
        $applied = $data['executions'][$instruction->appliedExecutionId ?? $instruction->executionId] ?? null;

        return $this->result((bool) $applied, $applied ? 'Test add-on is present' : 'Test add-on is absent', [
            'applied' => (bool) $applied,
            'state' => $data['state'][$instruction->parameter] ?? null,
        ]);
    }

    public function listPackages(Server $server): array
    {
        return [];
    }

    public function create(Service $service): array
    {
        return $this->result(true, 'Test service created');
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return $this->result(true, 'Test service suspended');
    }

    public function unsuspend(Service $service): array
    {
        return $this->result(true, 'Test service unsuspended');
    }

    public function terminate(Service $service): array
    {
        return $this->result(true, 'Test service terminated');
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return $this->result(true, 'Test password changed');
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return $this->result(true, 'Test package changed');
    }

    public function usageUpdate(Server $server): array
    {
        return ['updated' => 0, 'errors' => 0];
    }

    public function testConnection(Server $server): bool
    {
        return true;
    }

    public function getConfigFields(): array
    {
        return [];
    }

    private function assertAvailable(): void
    {
        if (! app()->environment(['local', 'testing'])
            || ! config('addons.fulfillment.test_module_enabled', false)) {
            throw new AddonModuleUnavailableException('The AddonTest module is only available in local/testing.');
        }
    }

    private function data(Service $service): array
    {
        $data = $service->module_data ?? [];

        return [
            'state' => is_array($data['addon_test']['state'] ?? null) ? $data['addon_test']['state'] : [],
            'executions' => is_array($data['addon_test']['executions'] ?? null) ? $data['addon_test']['executions'] : [],
        ];
    }

    private function withData(Service $service, array $data): array
    {
        $moduleData = $service->module_data ?? [];
        $moduleData['addon_test'] = $data;

        return $moduleData;
    }

    private function nextValue(AddonInstruction $instruction, mixed $previous): mixed
    {
        return match ($instruction->operation) {
            'increment' => (float) ($previous ?? 0) + (float) $instruction->value,
            'decrement' => (float) ($previous ?? 0) - (float) $instruction->value,
            'set' => $instruction->value,
            'attach', 'detach' => $instruction->value,
            default => $previous,
        };
    }

    private function result(bool $success, string $message, array $data = []): array
    {
        return compact('success', 'message', 'data');
    }
}
