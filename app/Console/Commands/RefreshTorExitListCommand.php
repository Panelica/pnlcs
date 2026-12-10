<?php

namespace App\Console\Commands;

use App\Services\TorExitList;
use Illuminate\Console\Command;

class RefreshTorExitListCommand extends Command
{
    protected $signature = 'pnlcs:tor-exit-list';

    protected $description = 'Download the Tor Project\'s list of exit addresses, used to refuse sign-ups from Tor (TorExitBlock)';

    public function handle(TorExitList $list): int
    {
        $count = $list->refresh();

        // Not a failure of the run: the previous list stays in use and the
        // reason is in the log; the next hourly run tries again.
        if ($count === null) {
            $this->warn('The list could not be downloaded; the previous one is kept (see the log).');

            return self::SUCCESS;
        }

        $this->info("Tor exit list: {$count} addresses.");

        return self::SUCCESS;
    }
}
