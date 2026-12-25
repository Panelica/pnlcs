<?php

use App\Contracts\ServerModuleInterface;
use App\Contracts\ServiceExpiryProvider;
use App\Mail\ServiceExpiryNoticeMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\CancellationRequest;
use App\Models\Client;
use App\Models\EmailTemplate;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceExpiryNotice;
use App\Models\Setting;
use App\Services\Module\ModuleRegistry;
use App\Services\ServiceExpiryNoticeService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * The notice sent some days before a service ends without renewing: renewal
 * switched off, a cancellation at the end of the period, or an end date the
 * server module reports.
 */

/** An active service due in $days days, renewal switched off unless told otherwise. */
function senService(int $days = 15, array $service = [], array $product = []): Service
{
    return Service::factory()->create($service + [
        'client_id' => Client::factory()->create(['email' => 'owner@customer.test', 'first_name' => 'Ada'])->id,
        'product_id' => Product::factory()->create($product + ['name' => 'Hosting Base', 'group_id' => ProductGroup::factory()->create()->id])->id,
        'status' => 'active', 'domain' => 'example.test', 'auto_renew' => false,
        'next_due_date' => Carbon::today()->addDays($days),
    ])->fresh();
}

/** The days left each queued notice announced, in the order they were queued. */
function senQueuedDays(): array
{
    return Mail::queued(ServiceExpiryNoticeMail::class)->map(fn (ServiceExpiryNoticeMail $mail) => $mail->daysLeft)->all();
}

beforeEach(function () {
    Carbon::setTestNow('2027-03-01 08:45:00');
    Setting::set(ServiceExpiryNoticeService::SETTING, '15, 7, 1');
});

test('nothing is sent while no days are set', function () {
    Mail::fake();
    Setting::set(ServiceExpiryNoticeService::SETTING, '');
    senService(7);

    $this->artisan('pnlcs:service-expiry-notices')->expectsOutputToContain('is off')->assertSuccessful();

    Mail::assertNothingQueued();
});

test('a service with renewal switched off is told on each of the days set, once', function () {
    Mail::fake();
    $service = senService(16);
    $notices = app(ServiceExpiryNoticeService::class);

    // From sixteen days before the end to the day after it, two runs a day.
    for ($day = 0; $day <= 17; $day++) {
        Carbon::setTestNow(Carbon::parse('2027-03-01 08:45:00')->addDays($day));
        $notices->run();
        $notices->run();
    }

    expect(senQueuedDays())->toBe([15, 7, 1]);
    Mail::assertQueued(ServiceExpiryNoticeMail::class, fn (ServiceExpiryNoticeMail $mail) => $mail->hasTo('owner@customer.test')
        && $mail->service->is($service) && $mail->reason === 'no_renewal' && $mail->date === Carbon::parse('2027-03-17')->format(date_fmt()));
    expect(ServiceExpiryNotice::where('service_id', $service->id)->orderByDesc('days_before')->pluck('days_before')->all())->toBe([15, 7, 1]);
});

test('days the scheduler missed are not made up for: only the nearest notice goes out', function () {
    Mail::fake();
    senService(5);
    $notices = app(ServiceExpiryNoticeService::class);

    $notices->run();
    $notices->run();

    // Five days left: the notice of a week, not also the one of fifteen days.
    expect(senQueuedDays())->toBe([5]);
    expect(ServiceExpiryNotice::pluck('days_before')->all())->toBe([7]);
});

test('renewal switched off with little time left is told at the next run, then on the days set', function () {
    Mail::fake();
    senService(10);
    $notices = app(ServiceExpiryNoticeService::class);

    for ($day = 0; $day <= 10; $day++) {
        Carbon::setTestNow(Carbon::parse('2027-03-01 08:45:00')->addDays($day));
        $notices->run();
    }

    expect(senQueuedDays())->toBe([10, 7, 1]);
});

test('a service that does not end, or is not the customer\'s to be told about, gets nothing', function (Closure $make) {
    Mail::fake();
    $make();

    expect(app(ServiceExpiryNoticeService::class)->run())->toBe([]);

    Mail::assertNothingQueued();
    expect(ServiceExpiryNotice::count())->toBe(0);
})->with([
    'renews automatically' => [fn () => senService(7, ['auto_renew' => true])],
    'suspended' => [fn () => senService(7, ['status' => 'suspended'])],
    'terminated' => [fn () => senService(7, ['status' => 'terminated'])],
    'free product, whose due date is not an end' => [fn () => senService(7, [], ['pay_type' => 'free'])],
    'one-time product' => [fn () => senService(7, [], ['pay_type' => 'onetime'])],
    'free cycle on a recurring product' => [fn () => senService(7, ['billing_cycle' => 'Free Account'])],
    'one-time cycle on a recurring product' => [fn () => senService(7, ['billing_cycle' => 'One Time'])],
    'no due date' => [fn () => senService(7, ['next_due_date' => null])],
    'ends today' => [fn () => senService(0)],
    'already past its due date' => [fn () => senService(-3)],
    'further away than the first notice' => [fn () => senService(16)],
    'cancellation that takes effect at once' => [fn () => CancellationRequest::create(['service_id' => senService(7)->id, 'type' => 'Immediate'])],
    'customer without an address' => [fn () => senService(7)->client->forceFill(['email' => ''])->save()],
]);

test('a cancellation at the end of the period is told as what the customer asked for', function () {
    Mail::fake();
    $service = senService(7, ['auto_renew' => true]);
    CancellationRequest::create(['service_id' => $service->id, 'type' => 'End of Billing Period']);

    app(ServiceExpiryNoticeService::class)->run();

    Mail::assertQueued(ServiceExpiryNoticeMail::class, fn (ServiceExpiryNoticeMail $mail) => $mail->reason === 'cancellation' && $mail->daysLeft === 7);
});

test('a cancellation already acted on says nothing about a service that renews', function () {
    Mail::fake();
    $service = senService(7, ['auto_renew' => true]);
    CancellationRequest::create(['service_id' => $service->id, 'type' => 'End of Billing Period', 'processed_at' => now()]);

    app(ServiceExpiryNoticeService::class)->run();

    Mail::assertNothingQueued();
});

test('an end date reported by the server module comes before the billing dates', function (?string $reported, array $expected) {
    Mail::fake();
    $server = Server::factory()->create(['type' => 'trialpanel', 'active' => true]);
    // Free and renewing: without the module this service would never be told.
    $service = senService(40, ['server_id' => $server->id, 'auto_renew' => true], ['pay_type' => 'free']);
    $module = Mockery::mock(ServerModuleInterface::class, ServiceExpiryProvider::class);
    $module->shouldReceive('serviceExpiresOn')->andReturn($reported ? Carbon::parse($reported) : null);
    $registry = Mockery::mock(ModuleRegistry::class);
    $registry->shouldReceive('getServerModule')->with('trialpanel')->andReturn($module);

    (new ServiceExpiryNoticeService($registry))->run();

    expect(Mail::queued(ServiceExpiryNoticeMail::class)->map(fn (ServiceExpiryNoticeMail $mail) => [$mail->reason, $mail->daysLeft])->all())->toBe($expected);
})->with([
    'a trial ending in a week' => ['2027-03-08 23:59:59', [['fixed_term', 7]]],
    'no end of its own' => [null, []],
]);

test('a module that fails leaves the billing dates to decide', function () {
    Mail::fake();
    $server = Server::factory()->create(['type' => 'trialpanel', 'active' => true]);
    senService(7, ['server_id' => $server->id]);
    $module = Mockery::mock(ServerModuleInterface::class, ServiceExpiryProvider::class);
    $module->shouldReceive('serviceExpiresOn')->andThrow(new RuntimeException('server down'));
    $registry = Mockery::mock(ModuleRegistry::class);
    $registry->shouldReceive('getServerModule')->andReturn($module);

    (new ServiceExpiryNoticeService($registry))->run();

    Mail::assertQueued(ServiceExpiryNoticeMail::class, fn (ServiceExpiryNoticeMail $mail) => $mail->reason === 'no_renewal');
});

test('a new end date is told again', function () {
    Mail::fake();
    $service = senService(7);
    $notices = app(ServiceExpiryNoticeService::class);
    $notices->run();

    // Renewed for a year by hand, renewal still off: a year later it ends again.
    $service->update(['next_due_date' => Carbon::today()->addDays(7)->addYear()]);
    Carbon::setTestNow(Carbon::now()->addYear());
    $notices->run();

    expect(Mail::queued(ServiceExpiryNoticeMail::class))->toHaveCount(2);
    expect(ServiceExpiryNotice::where('service_id', $service->id)->count())->toBe(2);
});

test('renewal switched back on stops the notices still to come', function () {
    Mail::fake();
    $service = senService(15);
    $notices = app(ServiceExpiryNoticeService::class);
    $notices->run();

    $service->update(['auto_renew' => true]);
    Carbon::setTestNow(Carbon::now()->addDays(8));
    $notices->run();

    expect(senQueuedDays())->toBe([15]);
});

test('a dry run lists what would be sent and neither stores nor sends', function () {
    Mail::fake();
    $service = senService(7);

    $this->artisan('pnlcs:service-expiry-notices --dry-run')
        ->expectsOutputToContain("Service #{$service->id} example.test: ends 2027-03-08 (no_renewal), in 7 day(s), notice of 7 day(s)")
        ->expectsOutputToContain('Would send 1 notice(s)')
        ->assertSuccessful();

    Mail::assertNothingQueued();
    expect(ServiceExpiryNotice::count())->toBe(0);
});

test('the days are read as whole days from 1 to 365, in any order and written once', function (string $setting, array $days) {
    Setting::set(ServiceExpiryNoticeService::SETTING, $setting);

    expect(app(ServiceExpiryNoticeService::class)->days())->toBe($days);
})->with([
    'the usual three' => ['15, 7, 1', [1, 7, 15]],
    'out of order, repeated, other separators' => ['7;15 1,1', [1, 7, 15]],
    'what is not a day is left out' => ['0, -3, x, 400, 30', [30]],
    'empty' => ['', []],
]);

test('the built-in email says when the service ends, why, and how to keep it', function (string $reason, int $daysLeft, array $says) {
    EmailTemplate::where('name', 'Service Expiry Notice')->delete();
    $service = senService($daysLeft);

    $html = (new ServiceExpiryNoticeMail($service, $service->next_due_date, $daysLeft, $reason))->render();

    expect($html)->toContain('Hosting Base')->toContain('example.test')
        ->toContain($service->next_due_date->format(date_fmt()))
        ->toContain(route('client.services.show', $service));
    foreach ($says as $text) {
        expect($html)->toContain($text);
    }
})->with([
    'renewal off, a week before' => ['no_renewal', 7, ['in 7 days', 'Automatic renewal is switched off', 'switch automatic renewal back on']],
    'cancellation, the day before' => ['cancellation', 1, ['ends tomorrow', 'You asked to cancel it', 'changed your mind']],
    'fixed term' => ['fixed_term', 15, ['in 15 days', 'set up for a fixed time', 'contact us before that date']],
]);

test('a reworded template gets the end date, the days left and the reason', function () {
    (new EmailTemplateSeeder)->run();
    EmailTemplate::where('name', 'Service Expiry Notice')->where('language', 'en')->update(['custom' => true]);
    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });
    $service = senService(7);

    app(ServiceExpiryNoticeService::class)->run();

    $date = $service->next_due_date->format(date_fmt());
    expect($sent)->toHaveCount(1);
    expect($sent[0]->getSubject())->toContain("Your service ends on {$date} - Hosting Base");
    expect($sent[0]->getHtmlBody())->toContain("ends on {$date}, in 7 day(s)")
        ->toContain('Automatic renewal is switched off')
        ->toContain('switch automatic renewal back on')
        ->not->toContain('{expiry_reason}')
        ->not->toContain('{service_end_date}');
});

test('staff set the days in the general settings, as whole days separated by commas', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ServiceExpiryNoticeDays' => '15, 7, 1'])
        ->assertSessionHasNoErrors();
    expect(app(ServiceExpiryNoticeService::class)->days())->toBe([1, 7, 15]);

    foreach (['a week', '0', '400', '7,,1'] as $refused) {
        $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ServiceExpiryNoticeDays' => $refused])
            ->assertSessionHasErrors('ServiceExpiryNoticeDays');
    }
    expect(Setting::get(ServiceExpiryNoticeService::SETTING))->toBe('15, 7, 1');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['ServiceExpiryNoticeDays' => ''])
        ->assertSessionHasNoErrors();
    expect(app(ServiceExpiryNoticeService::class)->days())->toBe([]);
});
