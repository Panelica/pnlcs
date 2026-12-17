<?php

namespace Modules\Ksef;

use Illuminate\Support\Facades\Cache;

/**
 * Queues a manual KSeF import for the scheduler. The web request only writes
 * a short-lived flag and returns immediately; the every-minute schedule event
 * picks it up and runs the CLI import outside the HTTP request, so a full
 * import (throttled to KSeF's request limit) cannot hit the gateway timeout.
 */
class KsefImportLauncher
{
    public const RUNNING_KEY = 'ksef-import-running';

    public const REQUEST_KEY = 'ksef-import-requested';

    /**
     * @return array{started: bool, message: string}
     */
    public function start(): array
    {
        $rateLimitedUntil = (int) Cache::get('ksef-rate-limited-until', 0);
        if ($rateLimitedUntil > time()) {
            return ['started' => false, 'message' => __('messages.ksef.rate_limited', [
                'minutes' => max(1, (int) ceil(($rateLimitedUntil - time()) / 60)),
            ])];
        }

        if (Cache::has(self::RUNNING_KEY)) {
            return ['started' => false, 'message' => __('messages.ksef.import_already_running')];
        }

        Cache::put(self::REQUEST_KEY, now()->toIso8601String(), 600);

        return ['started' => true, 'message' => __('messages.ksef.import_queued')];
    }
}
