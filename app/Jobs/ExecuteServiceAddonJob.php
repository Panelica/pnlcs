<?php

namespace App\Jobs;

use App\Models\ServiceAddonExecution;
use App\Services\Addons\AddonExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExecuteServiceAddonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $timeout = 300;

    public function __construct(public int $executionId) {}

    public function handle(AddonExecutionService $executor): void
    {
        $execution = ServiceAddonExecution::find($this->executionId);

        if (! $execution) {
            return;
        }

        $executor->execute($execution);
    }
}
