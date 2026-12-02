<?php

namespace App\Console\Commands;

use App\Models\ModuleQueue;
use App\Services\NotificationService;
use App\Services\ProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ModuleQueueProcessCommand extends Command
{
    protected $signature = 'pnlcs:module-queue {--id= : Process a single queue entry immediately}';

    protected $description = 'Retry failed server module actions (create/suspend/unsuspend/terminate/renew)';

    /** How long a worker owns a row before another worker may claim it. */
    private const LEASE_MINUTES = 15;

    public function handle(ProvisioningService $provisioning): int
    {
        $query = ModuleQueue::query()->with('service.product');

        if ($this->option('id')) {
            $query->whereKey((int) $this->option('id'))->where('status', 'pending');
        } else {
            $query->due();
        }

        $entries = $query->orderBy('id')->limit(25)->get();
        $worker = $this->workerId();

        foreach ($entries as $entry) {
            $claimed = ModuleQueue::query()
                ->whereKey($entry->id)
                ->where('status', 'pending')
                ->where(function ($query): void {
                    $query->whereNull('locked_until')->orWhere('locked_until', '<=', now());
                })
                ->update([
                    'locked_until' => now()->addMinutes(self::LEASE_MINUTES),
                    'locked_by' => $worker,
                ]);

            if ($claimed === 0) {
                $this->warn("Queue #{$entry->id} is already being processed");

                continue;
            }

            try {
                $entry->refresh();
                $service = $entry->service;

                if (! $service) {
                    $entry->update([
                        'status' => 'cancelled',
                        'last_error' => 'Service no longer exists',
                        'locked_until' => null,
                        'locked_by' => null,
                    ]);

                    continue;
                }

                $entry->increment('attempts');

                $result = match ($entry->action) {
                    'create' => $provisioning->createAccount($service, queueOnFail: false),
                    'suspend' => $provisioning->suspendAccount($service, (string) ($entry->payload['reason'] ?? ''), queueOnFail: false),
                    'unsuspend' => $provisioning->unsuspendAccount($service, queueOnFail: false),
                    'terminate' => $provisioning->terminateAccount($service, queueOnFail: false),
                    'renew' => $provisioning->renewAccount($service, queueOnFail: false)
                        ?? ['success' => false, 'message' => 'No server module configured to renew this service'],
                    default => ['success' => false, 'message' => "Unknown action '{$entry->action}'"],
                };

                if ($result['success'] ?? false) {
                    $entry->update([
                        'status' => 'completed',
                        'completed_at' => now(),
                        'last_error' => null,
                        'error_code' => null,
                        'locked_until' => null,
                        'locked_by' => null,
                    ]);
                    $this->info("Queue #{$entry->id} ({$entry->action}, service #{$service->id}): completed");

                    continue;
                }

                $error = $result['message'] ?? 'unknown error';
                $retryable = ProvisioningService::retryableFromResult($result);
                $retryAfter = ProvisioningService::retryAfterFromResult($result);
                $errorCode = ProvisioningService::errorCodeFromResult($result);

                // A refusal about the record reads the same on the fifth attempt
                // as on the first. Retrying it delays the alert that says
                // somebody has to look at it.
                $hopeless = $retryable === false
                    || ($retryable === null && ProvisioningService::willNeverSucceed($error));

                if ($hopeless || $entry->attempts >= $entry->max_attempts) {
                    $entry->update([
                        'status' => 'failed',
                        'last_error' => $error,
                        'error_code' => $errorCode,
                        'next_attempt_at' => null,
                        'locked_until' => null,
                        'locked_by' => null,
                    ]);
                    Log::error("ModuleQueue #{$entry->id} permanently failed after {$entry->attempts} attempts", [
                        'service_id' => $service->id,
                        'action' => $entry->action,
                        'error_code' => $errorCode,
                        'error' => $error,
                    ]);
                    app(NotificationService::class)->dispatch('module.failed_permanently', [
                        'event_type' => 'module.failed_permanently',
                        'subject' => 'Module action permanently failed',
                        'message' => $hopeless
                            ? "Module '{$entry->action}' for service #{$service->id} ({$service->domain}) cannot succeed and will NOT be retried: {$error}"
                            : "Module '{$entry->action}' for service #{$service->id} ({$service->domain}) failed {$entry->attempts} times and will NOT be retried: {$error}",
                        'service_id' => $service->id,
                        'action' => $entry->action,
                        'error_code' => $errorCode,
                    ]);
                } else {
                    // A module may ask for its own delay; otherwise keep the
                    // historical exponential backoff: 5, 10, 20, 40... minutes.
                    $delayMinutes = 5 * (2 ** max(0, $entry->attempts - 1));
                    $next = $retryAfter !== null ? now()->addSeconds($retryAfter) : now()->addMinutes($delayMinutes);
                    $entry->update([
                        'next_attempt_at' => $next,
                        'last_error' => $error,
                        'error_code' => $errorCode,
                        'locked_until' => null,
                        'locked_by' => null,
                    ]);
                    $this->warn("Queue #{$entry->id} ({$entry->action}): retry at {$next} — {$error}");
                }
            } finally {
                // A row we still own and did not finish goes back to the pool,
                // so a failure between the claim and the result cannot hold it
                // for the whole lease.
                ModuleQueue::query()
                    ->whereKey($entry->id)
                    ->where('locked_by', $worker)
                    ->where('status', 'pending')
                    ->update(['locked_until' => null, 'locked_by' => null]);
            }
        }

        return self::SUCCESS;
    }

    private function workerId(): string
    {
        $host = gethostname();

        return substr(($host !== false ? $host : 'worker').':'.getmypid(), 0, 64);
    }
}
