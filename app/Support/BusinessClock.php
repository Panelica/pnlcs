<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * The operator's clock for business dates.
 *
 * Timestamps are stored in UTC and stay that way. A document, however, belongs
 * to the operator's calendar day: an invoice written at 00:30 in Warsaw is
 * dated that day (and across New Year takes that year's number series) while
 * UTC is still on the day before. Everything that needs a calendar date - or
 * the year/month in a document number - asks this clock instead of calling
 * now() or today() directly.
 *
 * Resolved once per request/instance: Setting::get() is a query every time.
 */
final class BusinessClock
{
    private ?string $timezone = null;

    /**
     * The timezone the operator picked in Settings -> General, or the app
     * timezone when it is unset or invalid.
     */
    public function timezone(): string
    {
        if ($this->timezone !== null) {
            return $this->timezone;
        }

        $fallback = (string) config('app.timezone', 'UTC');

        try {
            $stored = trim((string) Setting::get('Timezone', ''));
        } catch (Throwable) {
            $stored = '';
        }

        if ($stored === '' || ! in_array($stored, timezone_identifiers_list(), true)) {
            $stored = $fallback;
        }

        return $this->timezone = $stored;
    }

    /** The current instant on the operator's clock. */
    public function now(): CarbonImmutable
    {
        return now($this->timezone())->toImmutable();
    }

    /** Today's date on the operator's calendar, as Y-m-d. */
    public function today(): string
    {
        return $this->now()->toDateString();
    }

    public function year(): int
    {
        return $this->now()->year;
    }

    public function month(): int
    {
        return $this->now()->month;
    }

    /**
     * A timestamp/instant written as the operator's calendar date (Y-m-d).
     *
     * Date-only values are already calendar dates, not instants: converting
     * them to another timezone could move them to the day before, so they are
     * returned unchanged. Null for empty or unparseable values.
     */
    public function localDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if ($value instanceof DateTimeInterface) {
                return CarbonImmutable::instance($value)
                    ->setTimezone($this->timezone())
                    ->toDateString();
            }

            $text = trim((string) $value);

            if ($text === '') {
                return null;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
                return CarbonImmutable::createFromFormat('!Y-m-d', $text)->toDateString() === $text
                    ? $text
                    : null;
            }

            return CarbonImmutable::parse($text)
                ->setTimezone($this->timezone())
                ->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /** Forget the cached timezone (tests, or a long-running worker after a setting change). */
    public function flush(): void
    {
        $this->timezone = null;
    }
}
