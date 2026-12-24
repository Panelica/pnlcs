<?php

namespace App\Console\Commands;

use App\Services\ServiceExpiryNoticeService;
use Illuminate\Console\Command;

/**
 * Emails the customers whose services are about to end without renewing:
 * renewal switched off, a cancellation at the end of the period, or an end
 * date the server module reports. Does nothing while ServiceExpiryNoticeDays
 * is empty.
 */
class ServiceExpiryNoticesCommand extends Command
{
    protected $signature = 'pnlcs:service-expiry-notices
        {--dry-run : List what would be sent, without storing or sending}';

    protected $description = 'Tell customers ahead of time that a service ends without renewing';

    public function handle(ServiceExpiryNoticeService $notices): int
    {
        if ($notices->days() === []) {
            $this->info('The service expiry notice is off (General settings).');

            return Command::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $sent = $notices->run($dryRun);

        foreach ($sent as $notice) {
            $service = $notice['service'];
            $this->line("Service #{$service->id} ".($service->domain ?: ($service->product?->name ?? '-'))
                .": ends {$notice['ends_on']->toDateString()} ({$notice['reason']}), in {$notice['days_left']} day(s),"
                ." notice of {$notice['days_before']} day(s)");
        }

        $this->info(($dryRun ? 'Dry run. Would send ' : 'Sent ').count($sent).' notice(s).');

        return Command::SUCCESS;
    }
}
