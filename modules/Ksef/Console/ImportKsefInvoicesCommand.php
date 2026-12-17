<?php

namespace Modules\Ksef\Console;

use App\Services\AddonManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Modules\Ksef\KsefImportLauncher;
use Modules\Ksef\KsefInvoiceImporter;

class ImportKsefInvoicesCommand extends Command
{
    protected $signature = 'pnlcs:ksef-import-invoices';

    protected $description = 'Import sales and cost invoices from KSeF';

    public function handle(AddonManager $addons, KsefInvoiceImporter $importer): int
    {
        if (! $addons->isActive('ksef')) {
            return self::SUCCESS;
        }

        // The manual-import request flag is consumed by whichever import runs
        // next (the every-minute scheduler event or the regular four-hour one).
        Cache::forget(KsefImportLauncher::REQUEST_KEY);

        $rateLimitedUntil = (int) Cache::get('ksef-rate-limited-until', 0);
        if ($rateLimitedUntil > time()) {
            $this->warn('KSeF rate limit cooldown active.');

            return self::SUCCESS;
        }

        Cache::forget('ksef-import-retry-at');

        if (Cache::has(KsefImportLauncher::RUNNING_KEY)) {
            $this->warn('KSeF import is already running.');

            return self::SUCCESS;
        }

        Cache::put(KsefImportLauncher::RUNNING_KEY, now()->toIso8601String(), 7200);

        try {
            $result = $importer->import();

            $this->line(sprintf(
                '%s: fetched %d, created %d, updated %d, errors %d',
                $result['status'],
                $result['fetched'],
                $result['created'],
                $result['updated'],
                $result['errors'],
            ));

            if ($result['status'] === 'error') {
                $this->error($result['message']);
            }

            return $result['status'] === 'error' ? self::FAILURE : self::SUCCESS;
        } finally {
            Cache::forget(KsefImportLauncher::RUNNING_KEY);
        }
    }
}
