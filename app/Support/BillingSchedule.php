<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * When the daily billing chain runs.
 *
 * The chain in routes/console.php is not seven independent times. Each job is
 * placed after the one it depends on and ahead of the one that would undo it
 * (AutoChargeCommand's docblock has the reasoning for every gap), so an
 * operator who wants billing at another hour must move all of it together:
 * one start time, and every job at a fixed distance from it.
 *
 * The start is the BillingRunTime setting, HH:MM in the application time zone
 * (config('app.timezone'), UTC as shipped), which has no daylight saving. If
 * that zone is changed to one that has, a start near the change-over hour can
 * repeat or be skipped that day.
 *
 * A start late in the evening puts midnight inside the chain, and the jobs
 * that punish decide eligibility by calendar date rather than by distance from
 * the start. A start from 22:30 to 23:14 leaves the card charge (+45) before
 * midnight and the suspension (+60) or the late fee (+90) after it, so those
 * two run for a date whose charge retry is still some twenty-three hours away
 * instead of an hour behind them. The settings form refuses such a start
 * (splitsCharge()). From 23:15 the whole tail lands on one date again.
 */
final class BillingSchedule
{
    public const SETTING = 'BillingRunTime';

    public const DEFAULT_START = '06:00';

    /**
     * Minutes from the start for each job in the chain. The distances are the
     * ones the chain has always had (06:00, 06:30, 06:45, 07:00, 07:30, 08:00),
     * with the jobs that exist to run "before billing" ahead of it, each at
     * the distance it had from 06:00 (04:30, 05:20, 05:30, 05:50).
     */
    public const OFFSETS = [
        'pnlcs:db-backup' => -90,
        'pnlcs:tax-rates-update' => -40,
        'pnlcs:currency-update' => -30,
        'pnlcs:included-domains' => -10,
        'pnlcs:generate-invoices' => 0,
        'pnlcs:mark-overdue' => 30,
        'pnlcs:auto-charge' => 45,
        'pnlcs:auto-suspend' => 60,
        'pnlcs:apply-late-fees' => 90,
        'pnlcs:auto-terminate' => 120,
        'pnlcs:payment-reminders' => 120,
        'pnlcs:renewal-notice' => 210,
    ];

    /**
     * Minutes from the start until the last job that bills, charges or
     * suspends has been started - what isUnderWay() guards.
     *
     * The renewal notice (+210) is deliberately outside it: it only tells a
     * customer what the *next* billing day will invoice, so a start time saved
     * after it has run leaves nothing unfinished and no money unmoved.
     */
    public const LENGTH_MINUTES = 120;

    private const MINUTES_PER_DAY = 1440;

    /** Whether a value is a 24-hour HH:MM time. */
    public static function isValid(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
    }

    /**
     * The configured start, or the default.
     *
     * This is read while the schedule is being registered, which happens on
     * every artisan boot — including `migrate` on a fresh install, before the
     * settings table exists. A database that cannot answer must not take the
     * console down with it, so any failure to read means the default.
     */
    public static function start(): string
    {
        try {
            $stored = Setting::get(self::SETTING);
        } catch (Throwable) {
            return self::DEFAULT_START;
        }

        return self::isValid($stored) ? $stored : self::DEFAULT_START;
    }

    /**
     * The time of day for every job in the chain.
     *
     * @return array<string, string> command => HH:MM
     */
    public static function times(?string $start = null): array
    {
        $start ??= self::start();

        return array_map(fn (int $offset) => self::shift($start, $offset), self::OFFSETS);
    }

    /** A time of day moved by a number of minutes, wrapping at midnight. */
    public static function shift(string $time, int $minutes): string
    {
        $shifted = (self::minutesOfDay($time) + $minutes) % self::MINUTES_PER_DAY;
        $shifted = $shifted < 0 ? $shifted + self::MINUTES_PER_DAY : $shifted;

        return sprintf('%02d:%02d', intdiv($shifted, 60), $shifted % 60);
    }

    /**
     * Whether a chain starting at $start would be partway through at $now.
     *
     * Saving such a start drops the scheduler into the middle of a chain whose
     * earlier jobs never ran today: the card charge has been missed, and the
     * suspension and the late fee it exists to prevent are still to come.
     */
    public static function isUnderWay(string $start, CarbonInterface $now): bool
    {
        $elapsed = ($now->hour * 60 + $now->minute - self::minutesOfDay($start)) % self::MINUTES_PER_DAY;
        $elapsed = $elapsed < 0 ? $elapsed + self::MINUTES_PER_DAY : $elapsed;

        return $elapsed < self::LENGTH_MINUTES;
    }

    /**
     * Whether midnight falls between the card charge and the late fee, the last
     * job that punishes: see the class comment.
     */
    public static function splitsCharge(string $start): bool
    {
        $times = self::times($start);

        return $times['pnlcs:auto-charge'] > $times['pnlcs:apply-late-fees'];
    }

    /**
     * The start as a clock time in another zone, for showing an operator what
     * it means where they are. Null when the zone is not one PHP knows.
     */
    public static function startIn(string $timezone): ?string
    {
        try {
            return Carbon::createFromFormat('H:i', self::start(), (string) config('app.timezone', 'UTC'))
                ->setTimezone($timezone)
                ->format('H:i');
        } catch (Throwable) {
            return null;
        }
    }

    private static function minutesOfDay(string $time): int
    {
        if (! self::isValid($time)) {
            throw new \InvalidArgumentException("Not a 24-hour HH:MM time: {$time}");
        }

        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
