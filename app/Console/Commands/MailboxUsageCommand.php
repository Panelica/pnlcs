<?php

namespace App\Console\Commands;

use App\Services\MailboxUsageWarningService;
use Illuminate\Console\Command;

/**
 * Reads how full the mailboxes of the active services are, from the servers
 * whose module reports them, and emails the customers whose mailboxes are
 * nearly full. Does nothing while MailboxUsageWarningPercent is off.
 */
class MailboxUsageCommand extends Command
{
    protected $signature = 'pnlcs:mailbox-usage
        {--dry-run : Read the servers and list what would be sent, without storing or sending}';

    protected $description = 'Warn customers whose mailboxes are nearly full';

    public function handle(MailboxUsageWarningService $warnings): int
    {
        if ($warnings->threshold() === 0) {
            $this->info('The mailbox usage warning is off (General settings).');

            return Command::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = $warnings->run($dryRun);

        foreach ($report['warned'] as $warned) {
            $service = $warned['service'];
            $this->line("Service #{$service->id} ".($service->domain ?: '-').': '.$warned['mailboxes']
                ->map(fn ($mailbox) => "{$mailbox->address} {$mailbox->percent()}%")->implode(', '));
        }

        $line = ($dryRun ? 'Dry run. ' : '')."Read {$report['services']} service(s), "
            .($dryRun ? 'would warn ' : 'warned ').count($report['warned']).' customer(s)';
        if ($report['unanswered'] > 0) {
            $line .= ", {$report['unanswered']} without an answer from the server";
        }
        $this->info($line.'.');

        return Command::SUCCESS;
    }
}
