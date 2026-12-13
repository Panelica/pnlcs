<?php

use App\Mail\PasswordResetMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TorExitList;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * Bots open accounts with a stranger's address, each time from a new Tor exit,
 * and the captcha does not stop them. With TorExitBlock on, the forms that open
 * an account or mail somebody refuse Tor exits; the list is the Tor Project's
 * own, fetched every hour, and a bad download never empties it.
 */

const TOR_EXIT = '185.220.101.26';

function torListBody(int $count = 150, array $extra = []): string
{
    $lines = array_map(fn (int $i) => '171.25.193.'.($i % 250 + 1).PHP_EOL.'23.129.64.'.($i % 250 + 1), range(1, intdiv($count, 2)));

    return implode(PHP_EOL, [...$extra, ...$lines, TOR_EXIT]).PHP_EOL;
}

function torOn(): void
{
    Setting::set(TorExitList::SETTING, '1', 'general');
    Http::fake([TorExitList::SOURCE => Http::response(torListBody())]);
    app(TorExitList::class)->refresh();
}

function torSignUp(object $test, string $ip): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->from(route('client.register'))->post(route('client.register.submit'), [
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
        'password' => 'secret-enough', 'password_confirmation' => 'secret-enough',
        'address1' => '1 Test Street', 'city' => 'Istanbul', 'postcode' => '34000', 'country' => 'TR', 'tos' => '1',
    ]);
}

beforeEach(function () {
    Storage::fake('local');
});

test('the list keeps the addresses of the download and nothing else', function () {
    Http::fake([TorExitList::SOURCE => Http::response(torListBody(150, ['# comment', '<html>', 'not-an-ip', '']))]);

    $count = app(TorExitList::class)->refresh();
    $list = app(TorExitList::class);

    expect($count)->toBeGreaterThanOrEqual(TorExitList::MINIMUM)
        ->and($list->contains(TOR_EXIT))->toBeTrue()
        ->and($list->contains('192.0.2.10'))->toBeFalse()
        ->and($list->status()['count'])->toBe($count);
});

test('a download that is not the list keeps the previous one', function (string $body, int $status) {
    Http::fake([TorExitList::SOURCE => Http::sequence()->push(torListBody())->push($body, $status)]);
    app(TorExitList::class)->refresh();

    expect(app(TorExitList::class)->refresh())->toBeNull()
        ->and(app(TorExitList::class)->contains(TOR_EXIT))->toBeTrue();
})->with([
    'an error page' => ['<html>Service unavailable</html>', 503],
    'a page that is not the list' => ['<html><body>Hello</body></html>', 200],
    'a cut-off list' => ["185.220.101.1\n185.220.101.2\n", 200],
]);

test('a Tor exit cannot open an account; the form says why', function () {
    torOn();

    torSignUp($this, TOR_EXIT)
        ->assertRedirect(route('client.register'))
        ->assertSessionHasErrors(['email' => __('messages.error.tor_refused')]);

    expect(User::where('email', 'ada@example.test')->exists())->toBeFalse();
});

test('any other address signs up as before', function () {
    torOn();

    torSignUp($this, '192.0.2.10')->assertSessionHasNoErrors();

    expect(User::where('email', 'ada@example.test')->exists())->toBeTrue();
});

test('with the switch off a Tor exit signs up as before', function () {
    torOn();
    Setting::set(TorExitList::SETTING, '0', 'general');

    torSignUp($this, TOR_EXIT)->assertSessionHasNoErrors();

    expect(User::where('email', 'ada@example.test')->exists())->toBeTrue();
});

test('a Tor exit cannot ask for a reset link, send the contact form or open a ticket', function () {
    torOn();
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $client = Client::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => TOR_EXIT])->post(route('client.password.email'), ['email' => $user->email])
        ->assertSessionHasErrors(['email' => __('messages.error.tor_refused')]);
    $this->withServerVariables(['REMOTE_ADDR' => TOR_EXIT])->post(route('client.contact.submit'), ['name' => 'A', 'email' => 'a@example.test', 'subject' => 'S', 'message' => 'M'])
        ->assertSessionHasErrors(['email' => __('messages.error.tor_refused')]);
    $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => TOR_EXIT])->post(route('client.tickets.store'), ['subject' => 'S', 'message' => 'M'])
        ->assertSessionHasErrors(['email' => __('messages.error.tor_refused')]);

    Mail::assertNothingSent();
    Mail::assertNotSent(PasswordResetMail::class);
    expect(Ticket::where('client_id', $client->id)->count())->toBe(0);
});

test('at checkout only a visitor opening an account is refused, not a signed-in customer', function () {
    torOn();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->clients()->attach(Client::factory()->create()->id, ['owner' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => TOR_EXIT])->post(route('client.cart.process'), ['email' => 'guest@example.test'])
        ->assertSessionHasErrors(['email' => __('messages.error.tor_refused')]);

    $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => TOR_EXIT])->post(route('client.cart.process'), [])
        ->assertSessionDoesntHaveErrors(['email' => __('messages.error.tor_refused')]);
});

test('switching it on fetches the list at once, and the settings page shows it', function () {
    Http::fake([TorExitList::SOURCE => Http::response(torListBody())]);
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['manage_settings']])->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), [TorExitList::SETTING => '1']);

    expect(TorExitList::enabled())->toBeTrue()
        ->and(app(TorExitList::class)->contains(TOR_EXIT))->toBeTrue();
    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))
        ->assertOk()
        ->assertSee('data-tor-exit-status', false);
});

test('the list is fetched every hour while the switch is on, and not while off', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains((string) $e->command, 'pnlcs:tor-exit-list'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 * * * *')
        ->and($event->filtersPass(app()))->toBeFalse();

    Setting::set(TorExitList::SETTING, '1', 'general');

    expect($event->filtersPass(app()))->toBeTrue();
});

test('the list is fetched every hour while only the order score is on', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains((string) $e->command, 'pnlcs:tor-exit-list'));

    Setting::set(TorExitList::SCORE_SETTING, '40', 'general');

    expect(TorExitList::enabled())->toBeFalse()
        ->and($event->filtersPass(app()))->toBeTrue();
});

test('saving an order score fetches the list at once, and a score past 100 is refused', function () {
    Http::fake([TorExitList::SOURCE => Http::response(torListBody())]);
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['manage_settings']])->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), [TorExitList::SCORE_SETTING => '101'])
        ->assertSessionHasErrors(TorExitList::SCORE_SETTING);
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), [TorExitList::SCORE_SETTING => '70']);

    expect(TorExitList::score())->toBe(70)
        ->and(app(TorExitList::class)->contains(TOR_EXIT))->toBeTrue();
});
