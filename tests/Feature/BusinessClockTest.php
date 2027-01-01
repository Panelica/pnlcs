<?php

use App\Models\Setting;
use App\Support\BusinessClock;
use Illuminate\Support\Carbon;

/*
 * BusinessClock is the one place that knows the operator's calendar day.
 * Timestamps and stored values stay UTC; document dates, numbering and
 * anything calendar-based ask the clock.
 */

afterEach(function () {
    $this->travelBack();
});

test('the clock uses the operator timezone and calendar day', function () {
    Setting::set('Timezone', 'Europe/Warsaw');
    app(BusinessClock::class)->flush();
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    $clock = app(BusinessClock::class);

    expect($clock->timezone())->toBe('Europe/Warsaw')
        ->and($clock->today())->toBe('2027-01-01')
        ->and($clock->year())->toBe(2027)
        ->and($clock->month())->toBe(1)
        ->and($clock->now()->timezoneName)->toBe('Europe/Warsaw')
        ->and($clock->now()->format('H:i:s'))->toBe('00:30:00');
});

test('an unset or invalid timezone falls back to the app timezone', function () {
    Setting::where('setting', 'Timezone')->delete();
    app(BusinessClock::class)->flush();

    expect(app(BusinessClock::class)->timezone())->toBe(config('app.timezone'));

    Setting::set('Timezone', 'Mars/Olympus');
    app(BusinessClock::class)->flush();

    expect(app(BusinessClock::class)->timezone())->toBe(config('app.timezone'));
});

test('the timezone is resolved once until flushed', function () {
    Setting::set('Timezone', 'Europe/Warsaw');
    $clock = app(BusinessClock::class);
    $clock->flush();

    expect($clock->timezone())->toBe('Europe/Warsaw');

    Setting::set('Timezone', 'America/New_York');
    expect($clock->timezone())->toBe('Europe/Warsaw');

    $clock->flush();
    expect($clock->timezone())->toBe('America/New_York');
});

test('localDate converts instants to the operator day and keeps date-only values', function () {
    Setting::set('Timezone', 'Europe/Warsaw');
    app(BusinessClock::class)->flush();
    $clock = app(BusinessClock::class);

    expect($clock->localDate('2026-12-31T23:34:33+00:00'))->toBe('2027-01-01')
        ->and($clock->localDate(Carbon::parse('2026-12-31 23:30:00', 'UTC')))->toBe('2027-01-01')
        ->and($clock->localDate('2026-12-31'))->toBe('2026-12-31')
        ->and($clock->localDate('2026-07-01 22:30:00+00:00'))->toBe('2026-07-02')
        ->and($clock->localDate(null))->toBeNull()
        ->and($clock->localDate(''))->toBeNull()
        ->and($clock->localDate('not-a-date'))->toBeNull();
});

test('localDate handles a timezone behind UTC crossing the previous day', function () {
    Setting::set('Timezone', 'America/New_York');
    app(BusinessClock::class)->flush();

    expect(app(BusinessClock::class)->localDate('2027-01-01 02:00:00+00:00'))->toBe('2026-12-31');
});
