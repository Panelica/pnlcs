<?php

namespace App\Console\Commands;

use App\Enums\AddonExecutionStatus;
use App\Models\ServiceAddonExecution;
use App\Services\Addons\AddonExecutionService;
use Illuminate\Console\Command;

class ProcessAddonExecutionsCommand extends Command
{
    protected $signature = 'pnlcs:addon-executions:process {--limit=25 : Maximum executions to process} {--id= : Process one execution}';

    protected $description = 'Process pending and retryable service add-on executions';

    public function handle(AddonExecutionService $executor): int
    {
        if (! $executor->enabled()) {
            $this->info('Addon fulfillment is disabled.');

            return self::SUCCESS;
        }

        $reclaimed = $executor->reclaimStale(max(1, (int) $this->option('limit')));
        if ($reclaimed > 0) {
            $this->info('Reclaimed '.$reclaimed.' stale execution(s).');
        }

        $query = ServiceAddonExecution::query()
            ->whereIn('status', [
                AddonExecutionStatus::Pending->value,
                AddonExecutionStatus::Retry->value,
            ])
            ->where(function ($query): void {
                $query->whereNull('available_at')->orWhere('available_at', '<=', now());
            });

        if ($id = $this->option('id')) {
            $query->whereKey((int) $id);
        }

        $executions = $query->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get();

        foreach ($executions as $execution) {
            $executor->execute($execution);
        }

        $this->info('Processed '.$executions->count().' add-on execution(s).');

        return self::SUCCESS;
    }
}
