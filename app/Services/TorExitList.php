<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The addresses Tor traffic leaves the network from, to refuse sign-ups and
 * the other forms that mail somebody (TorExitBlock, off by default) and to
 * score an order placed from one (FraudTorExitScore, 0 by default, which is off).
 *
 * A site never sees who is behind Tor, only the exit relay; bots use it to
 * open accounts with a stranger's address from a fresh IP each time. The Tor
 * Project publishes the exits it has seen traffic leave from (not the ones the
 * relays merely announce), a plain list of IPv4 addresses that changes during
 * the day. It is fetched every hour while either is on and kept in a file,
 * so clearing the cache does not empty it. A download that does not look like
 * the list (an error page, a cut-off file) keeps the previous one.
 */
class TorExitList
{
    public const SETTING = 'TorExitBlock';

    /** The fraud score, 0 to 100, an order placed from a Tor exit gets; 0 is off. */
    public const SCORE_SETTING = 'FraudTorExitScore';

    public const SOURCE = 'https://check.torproject.org/torbulkexitlist';

    /** Fewer addresses than this is not the list; the network has well over a thousand exits. */
    public const MINIMUM = 100;

    private const FILE = 'tor-exit-list.txt';

    /** @var array<string, true>|null */
    private ?array $addresses = null;

    public static function enabled(): bool
    {
        return Setting::get(self::SETTING, '0') === '1';
    }

    public static function score(): int
    {
        return max(0, min(100, (int) Setting::get(self::SCORE_SETTING, '0')));
    }

    /** Whether the block or the score reads the list, so it is kept up to date. */
    public static function needed(): bool
    {
        return self::enabled() || self::score() > 0;
    }

    /** Whether $ip is a Tor exit. An empty or missing list lets everybody through. */
    public function contains(string $ip): bool
    {
        return isset($this->addresses()[$ip]);
    }

    /**
     * Download the list and keep it. Returns how many addresses it holds, or
     * null when the download failed or did not look like the list.
     */
    public function refresh(): ?int
    {
        try {
            $response = Http::timeout(20)->get(self::SOURCE);
        } catch (\Throwable $e) {
            Log::warning('Tor exit list: download failed: '.$e->getMessage());

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Tor exit list: download answered HTTP '.$response->status());

            return null;
        }

        $addresses = array_values(array_unique(array_filter(
            array_map('trim', preg_split('/\R/', (string) $response->body()) ?: []),
            fn (string $line) => filter_var($line, FILTER_VALIDATE_IP) !== false
        )));

        if (count($addresses) < self::MINIMUM) {
            Log::warning('Tor exit list: only '.count($addresses).' addresses in the download, the previous list is kept');

            return null;
        }

        Storage::disk('local')->put(self::FILE, implode("\n", $addresses)."\n");
        $this->addresses = null;

        return count($addresses);
    }

    /** @return array{count: int, updated_at: ?Carbon} for the settings screen */
    public function status(): array
    {
        $disk = Storage::disk('local');

        if (! $disk->exists(self::FILE)) {
            return ['count' => 0, 'updated_at' => null];
        }

        return ['count' => count($this->addresses()), 'updated_at' => Carbon::createFromTimestamp($disk->lastModified(self::FILE))];
    }

    /** Whether the kept list is missing or older than a day. */
    public function stale(): bool
    {
        $updated = $this->status()['updated_at'];

        return $updated === null || $updated->lt(now()->subDay());
    }

    /** @return array<string, true> */
    private function addresses(): array
    {
        if ($this->addresses === null) {
            $disk = Storage::disk('local');
            $lines = $disk->exists(self::FILE) ? preg_split('/\R/', (string) $disk->get(self::FILE)) : [];
            $this->addresses = array_fill_keys(array_filter($lines ?: []), true);
        }

        return $this->addresses;
    }
}
