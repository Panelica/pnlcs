<?php

namespace App\Console\Commands;

use App\Enums\ServiceStatus;
use App\Models\Service;
use App\Services\UnsuspendOnPaymentService;
use Illuminate\Console\Command;

class UnsuspendOnPaymentCommand extends Command
{
    protected $signature = 'pnlcs:unsuspend-on-payment';

    protected $description = 'Unsuspend services when their overdue invoices are paid';

    public function handle(UnsuspendOnPaymentService $unsuspender): int
    {
        // The scheduled sweep is the safety net: the payment event handles the
        // normal path immediately, and this catches a missed event, a manual
        // payment or a service that was still waiting on another debt.
        $services = Service::where('status', ServiceStatus::Suspended->value)->get();
        $unsuspended = 0;
        $skipped = 0;
        $stillBehind = 0;

        foreach ($services as $service) {
            match ($unsuspender->handle($service)) {
                'unsuspended' => $unsuspended++,
                'behind' => $stillBehind++,
                'skipped' => $skipped++,
                default => null,
            };
        }

        $this->info("Unsuspended {$unsuspended} service(s), {$stillBehind} left suspended over a debt still outstanding, {$skipped} left alone as unfixable.");

        return Command::SUCCESS;
    }
}
