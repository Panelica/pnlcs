<?php

use App\Mail\InvoiceCreatedMail;
use App\Mail\PaymentReminderMail;
use App\Mail\RenewalNoticeMail;
use App\Mail\ServiceSuspensionMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Setting;
use App\Support\BillingSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

/*
 * The time the daily billing chain runs is a setting (BillingRunTime).
 *
 * The chain used to be seven literal times in routes/console.php, 06:00 UTC
 * onwards, which an operator elsewhere in the world could not move. It is not
 * seven independent times, though: the card charge has to follow the invoices
 * and come before suspension and the late fee. So the setting is one start
 * time and the rest keep their distance from it.
 */

/**
 * routes/console.php registered again from the settings as they are now.
 *
 * @return array<int, Event>
 */
function brtSchedule(): array
{
    app()->forgetInstance(Schedule::class);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    return app(Schedule::class)->events();
}

/** @param array<int, Event> $events */
function brtEvent(array $events, string $command): Event
{
    $found = array_values(array_filter($events, fn (Event $e) => str_ends_with((string) $e->command, ' '.$command)));

    expect($found)->toHaveCount(1, "expected exactly one schedule entry for {$command}");

    return $found[0];
}

/**
 * @param  array<int, Event>  $events
 * @return array<string, string> command => cron expression, for the chain
 */
function brtChain(array $events): array
{
    $chain = [];
    foreach (array_keys(BillingSchedule::OFFSETS) as $command) {
        $chain[$command] = brtEvent($events, $command)->expression;
    }

    return $chain;
}

function brtAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
}

test('with nothing configured the chain runs at the times it always has', function () {
    Setting::where('setting', 'BillingRunTime')->delete();

    expect(brtChain(brtSchedule()))->toBe([
        'pnlcs:db-backup' => '30 4 * * *',
        'pnlcs:tax-rates-update' => '20 5 * * *',
        'pnlcs:currency-update' => '30 5 * * *',
        'pnlcs:included-domains' => '50 5 * * *',
        'pnlcs:generate-invoices' => '0 6 * * *',
        'pnlcs:mark-overdue' => '30 6 * * *',
        'pnlcs:auto-charge' => '45 6 * * *',
        'pnlcs:auto-suspend' => '0 7 * * *',
        'pnlcs:apply-late-fees' => '30 7 * * *',
        'pnlcs:auto-terminate' => '0 8 * * *',
        'pnlcs:payment-reminders' => '0 8 * * *',
        'pnlcs:renewal-notice' => '30 9 * * *',
    ]);
});

test('a configured start moves the whole chain and keeps every gap', function () {
    Setting::set('BillingRunTime', '20:00');

    expect(brtChain(brtSchedule()))->toBe([
        'pnlcs:db-backup' => '30 18 * * *',
        'pnlcs:tax-rates-update' => '20 19 * * *',
        'pnlcs:currency-update' => '30 19 * * *',
        'pnlcs:included-domains' => '50 19 * * *',
        'pnlcs:generate-invoices' => '0 20 * * *',
        'pnlcs:mark-overdue' => '30 20 * * *',
        'pnlcs:auto-charge' => '45 20 * * *',
        'pnlcs:auto-suspend' => '0 21 * * *',
        'pnlcs:apply-late-fees' => '30 21 * * *',
        'pnlcs:auto-terminate' => '0 22 * * *',
        'pnlcs:payment-reminders' => '0 22 * * *',
        'pnlcs:renewal-notice' => '30 23 * * *',
    ]);
});

test('a chain that crosses midnight wraps instead of producing an impossible time', function () {
    // 23:30 puts the charge, the suspension and the late fee all after
    // midnight, so they still share a date and still run in order. The starts
    // that split them, 22:30 to 23:14, are refused (below).
    Setting::set('BillingRunTime', '23:30');

    $chain = brtChain(brtSchedule());

    expect($chain['pnlcs:generate-invoices'])->toBe('30 23 * * *')
        ->and($chain['pnlcs:auto-charge'])->toBe('15 0 * * *')
        ->and($chain['pnlcs:apply-late-fees'])->toBe('0 1 * * *')
        ->and(BillingSchedule::shift('00:15', -90))->toBe('22:45');
});

test('the rescue sweep is not anchored to the start and still runs in the background ahead of suspension', function () {
    // Its cadence is a deadline set by the gateway's idempotency window, and
    // its place in registration order is what keeps a long sweep from standing
    // in front of the jobs that punish — neither may move with the setting.
    Setting::set('BillingRunTime', '20:00');
    $events = brtSchedule();

    $rescue = brtEvent($events, 'pnlcs:auto-charge --rescue');
    $position = fn (string $command) => array_search(brtEvent($events, $command), $events, true);

    expect($rescue->expression)->toBe('*/15 * * * *')
        ->and($rescue->runInBackground)->toBeTrue()
        ->and($position('pnlcs:auto-charge'))->toBeLessThan($position('pnlcs:auto-charge --rescue'))
        ->and($position('pnlcs:auto-charge --rescue'))->toBeLessThan($position('pnlcs:auto-suspend'))
        ->and($position('pnlcs:auto-charge --rescue'))->toBeLessThan($position('pnlcs:apply-late-fees'));
});

test('a stored value that is not a time falls back to the default rather than breaking the scheduler', function (string $stored) {
    Setting::set('BillingRunTime', $stored);

    expect(BillingSchedule::start())->toBe('06:00');
})->with(['', '6am', '24:00', '06:60', '6:00', '06:00:00']);

test('the schedule still registers when the settings cannot be read at all', function () {
    // artisan migrate on a fresh install boots routes/console.php before the
    // settings table exists. Pointing at a connection that is not configured
    // is the same failure from the schedule's side: the read throws.
    $default = config('database.default');
    config(['database.default' => 'brt_missing']);

    try {
        expect(BillingSchedule::start())->toBe('06:00')
            ->and(brtEvent(brtSchedule(), 'pnlcs:generate-invoices')->expression)->toBe('0 6 * * *');
    } finally {
        config(['database.default' => $default]);
    }
});

test('an administrator can set the start time', function () {
    $this->travelTo(Carbon::parse('2026-10-05 12:00:00'));

    $this->actingAs(brtAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => '20:00'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Setting::get('BillingRunTime'))->toBe('20:00');
});

test('anything that is not a 24-hour HH:MM time is refused and nothing is stored', function (?string $value) {
    Setting::set('BillingRunTime', '09:00');

    $this->actingAs(brtAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => $value])
        ->assertSessionHasErrors('BillingRunTime');

    expect(Setting::get('BillingRunTime'))->toBe('09:00');
})->with([null, '', '6am', '25:00', '6:00', '06:00:00']);

test('a start whose chain would already be partway through is refused', function () {
    // 10:50 with a 10:00 start is past the card charge (10:45) and ahead of
    // suspension (11:00) and the late fee (11:30): saving it would punish
    // customers whose stored card was never tried today.
    Setting::set('BillingRunTime', '06:00');
    $this->travelTo(Carbon::parse('2026-10-05 10:50:00'));
    $admin = brtAdmin();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => '10:00'])
        ->assertSessionHasErrors('BillingRunTime');
    expect(Setting::get('BillingRunTime'))->toBe('06:00');

    // The same time is fine once its chain is not in progress, and a start
    // still ahead is fine now.
    $this->actingAs($admin, 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => '11:00'])
        ->assertSessionHasNoErrors();
    expect(Setting::get('BillingRunTime'))->toBe('11:00');
});

test('a start with midnight between the charge and the suspension or the late fee is refused', function (string $start, bool $refused) {
    Setting::set('BillingRunTime', '06:00');
    $this->travelTo(Carbon::parse('2026-10-05 12:00:00'));

    $response = $this->actingAs(brtAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => $start]);

    $refused
        ? $response->assertSessionHasErrors(['BillingRunTime' => __('admin.settings.billing_run_time_midnight')])
        : $response->assertSessionHasNoErrors();
    expect(Setting::get('BillingRunTime'))->toBe($refused ? '06:00' : $start);
})->with([
    ['22:29', false], // charge 23:14, late fee 23:59
    ['22:30', true],  // charge 23:15, late fee 00:00
    ['23:14', true],  // charge 23:59, suspension 00:14
    ['23:15', false], // charge 00:00
]);

test('a later start on a day the chain has already run repeats nothing', function () {
    // What moving 06:00 to 20:00 at noon does: every job runs twice that day.
    Mail::fake();
    Setting::set('LateFeeType', 'flat');
    Setting::set('LateFeeAmount', '5');
    Setting::set('LateFeeMinDays', '3');
    Setting::set('ConsolidatedBillingDay', '1');
    Setting::set('RenewalNoticeDay', '5');
    $this->travelTo(Carbon::parse('2026-10-05 06:00:00'));

    // One customer who is behind, and one whose renewal comes next month.
    [$behind, $good] = Client::factory()->count(2)->create();
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id]);
    foreach ([[$behind, '2026-10-10'], [$good, '2026-11-08']] as [$client, $due]) {
        Service::factory()->create([
            'client_id' => $client->id, 'product_id' => $product->id, 'status' => 'active', 'auto_renew' => true,
            'billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => $due, 'domain' => uniqid().'.example.test',
        ]);
    }
    // 12 days late, for the fee, and three days ahead, for the reminder.
    foreach (['2026-09-23', '2026-10-08'] as $due) {
        Invoice::factory()->create(['client_id' => $behind->id, 'status' => 'unpaid', 'subtotal' => 20, 'total' => 20, 'due_date' => $due, 'date' => '2026-09-20'])
            ->forceFill(['created_at' => '2026-09-20 06:00:00'])->save();
    }

    $day = function () {
        foreach (['generate-invoices', 'mark-overdue', 'auto-charge', 'auto-suspend', 'apply-late-fees', 'auto-terminate', 'payment-reminders', 'renewal-notice'] as $command) {
            Artisan::call('pnlcs:'.$command);
        }

        return [
            'mails' => collect([InvoiceCreatedMail::class, ServiceSuspensionMail::class, PaymentReminderMail::class, RenewalNoticeMail::class])
                ->mapWithKeys(fn ($mail) => [class_basename($mail) => Mail::queued($mail)->count()])->all(),
            'invoices' => Invoice::count(),
            'late fees' => InvoiceItem::where('type', 'LateFee')->count(),
            'owed' => (float) Invoice::sum('total'),
            'services' => Service::orderBy('id')->get(['status', 'next_due_date'])->toArray(),
        ];
    };

    $morning = $day();
    // The first run did something in every step that could repeat.
    expect($morning['mails'])->toBe(['InvoiceCreatedMail' => 1, 'ServiceSuspensionMail' => 1, 'PaymentReminderMail' => 2, 'RenewalNoticeMail' => 1])
        ->and($morning['invoices'])->toBe(3)
        ->and($morning['late fees'])->toBe(1)
        ->and($morning['owed'])->toBe(55.0);

    $this->travelTo(Carbon::parse('2026-10-05 20:00:00'));
    expect($day())->toBe($morning);
});

test('saving the page without changing the start is never refused, even mid-chain', function () {
    // The invoicing form carries this field every time it is saved; an
    // operator changing something else at 06:50 must not be turned away.
    Setting::set('BillingRunTime', '06:00');
    $this->travelTo(Carbon::parse('2026-10-05 06:50:00'));

    $this->actingAs(brtAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['BillingRunTime' => '06:00', 'InvoiceDueDays' => '10'])
        ->assertSessionHasNoErrors();

    expect(Setting::get('InvoiceDueDays'))->toBe('10');
});

test('under way means from the start until the last job, across midnight too', function (string $start, string $now, bool $expected) {
    expect(BillingSchedule::isUnderWay($start, Carbon::parse('2026-10-05 '.$now)))->toBe($expected);
})->with([
    ['10:00', '09:59', false],
    ['10:00', '10:00', true],
    ['10:00', '11:59', true],
    ['10:00', '12:00', false],
    ['23:30', '00:45', true],
    ['23:30', '01:30', false],
]);

test('the settings page offers the field and says what it means in the display time zone', function () {
    Setting::set('BillingRunTime', '06:00');
    Setting::set('Timezone', 'Asia/Tokyo');

    $this->actingAs(brtAdmin(), 'admin')
        ->get(route('admin.settings.general'))
        ->assertOk()
        ->assertSee('name="BillingRunTime" value="06:00"', false)
        ->assertSee(__('admin.settings.billing_run_time_local', ['time' => '15:00', 'timezone' => 'Asia/Tokyo']));
});

test('the complete languages carry these strings', function (string $locale) {
    foreach (['billing_run_time', 'billing_run_time_hint', 'billing_run_time_local', 'billing_run_time_midnight', 'billing_run_time_under_way'] as $key) {
        // Compared with English as well: a missing key falls back to it.
        expect(trans("admin.settings.{$key}", [], $locale))
            ->not->toBe("admin.settings.{$key}")
            ->not->toBe(trans("admin.settings.{$key}", [], 'en'));
    }
})->with(['de', 'pl', 'tr', 'zh']);
