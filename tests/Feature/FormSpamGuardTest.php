<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Services\FormSpamGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/*
 * The public contact form opens a ticket for anybody, so it is where scripted
 * spam arrives. Two screens that involve nobody else: a honeypot field, always
 * on, and a minimum time between the form being rendered and posted, which the
 * operator sets.
 *
 * ContactController already refused a filled `website_url`, but no view ever
 * rendered an input by that name, so nothing could fill it.
 */

beforeEach(fn () => Mail::fake());

function guardRequest(array $input): Request
{
    return Request::create('/contact', 'POST', $input);
}

function stampFor(int $secondsAgo): string
{
    return Crypt::encryptString((string) (time() - $secondsAgo));
}

/** How many tickets the visitor in these tests has opened. */
function guardedTickets(): int
{
    return Ticket::where('email', 'visitor@example.test')->where('title', 'A question '.test()->name())->count();
}

/** Post the contact form as a visitor would, plus or minus what is under test. */
function postGuardedEnquiry(array $payload = [])
{
    $department = TicketDepartment::create(['name' => 'General', 'email' => 'dept@example.test', 'hidden' => false, 'sort_order' => 1]);

    // The route allows five posts a minute, which is not what is under test.
    return test()->withoutMiddleware(ThrottleRequests::class)->post(route('client.contact.submit'), array_merge([
        'name' => 'Visitor',
        'email' => 'visitor@example.test',
        'department_id' => $department->id,
        // Named after the test, so a count never includes another test's.
        'subject' => 'A question '.test()->name(),
        'message' => 'Please get back to me.',
        FormSpamGuard::STAMP => stampFor(30),
    ], $payload));
}

// ---------------------------------------------------------------------------
// The contact form itself
// ---------------------------------------------------------------------------

it('renders the trap and the stamp on the contact form', function () {
    TicketDepartment::create(['name' => 'General', 'hidden' => false, 'sort_order' => 1]);

    $this->get(route('client.contact'))
        ->assertOk()
        ->assertSee('name="'.FormSpamGuard::FIELD.'"', false)
        ->assertSee('name="'.FormSpamGuard::STAMP.'"', false);
});

it('opens a ticket for a visitor who leaves the trap alone', function () {
    postGuardedEnquiry()->assertSessionHasNoErrors();

    expect(guardedTickets())->toBe(1);
});

it('drops a message that arrives with the trap filled, and answers as if it had not', function () {
    postGuardedEnquiry([FormSpamGuard::FIELD => 'http://spam.test'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect(guardedTickets())->toBe(0);
});

it('drops a message whose trap arrives as an array rather than a string', function () {
    postGuardedEnquiry([FormSpamGuard::FIELD => ['http://spam.test']])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect(guardedTickets())->toBe(0);
});

it('drops a message sent back faster than the minimum the operator set', function () {
    Setting::set(FormSpamGuard::SETTING_MIN_SECONDS, '5');

    postGuardedEnquiry([FormSpamGuard::STAMP => stampFor(1)])->assertSessionHas('success');
    expect(guardedTickets())->toBe(0);

    postGuardedEnquiry([FormSpamGuard::STAMP => stampFor(30)]);
    expect(guardedTickets())->toBe(1);
});

it('keeps the stamp a visitor arrived with when the form comes back with an error', function () {
    Setting::set(FormSpamGuard::SETTING_MIN_SECONDS, '10');

    $opened = stampFor(30);

    postGuardedEnquiry(['subject' => '', FormSpamGuard::STAMP => $opened])
        ->assertSessionHasErrors('subject');

    // The re-rendered form carries the original stamp, so correcting the one
    // field and sending again is not refused for being too quick.
    $this->get(route('client.contact'))
        ->assertOk()
        ->assertSee('value="'.$opened.'"', false);
});

it('does not time anybody until the operator sets a minimum', function () {
    // No stamp at all: a form rendered before the feature existed, say.
    postGuardedEnquiry([FormSpamGuard::STAMP => null]);

    expect(guardedTickets())->toBe(1);
});

// ---------------------------------------------------------------------------
// The timing screen
// ---------------------------------------------------------------------------

it('refuses what cannot be shown to be old enough', function (array $input) {
    Setting::set(FormSpamGuard::SETTING_MIN_SECONDS, '3');

    expect(app(FormSpamGuard::class)->passes(guardRequest($input)))->toBeFalse();
})->with([
    'no stamp: a form we never rendered' => [[]],
    'a stamp it cannot read' => [[FormSpamGuard::STAMP => 'not-encrypted']],
    'a stamp sent as an array' => [[FormSpamGuard::STAMP => ['not-a-stamp']]],
    'a stamp reading the future' => [fn () => [FormSpamGuard::STAMP => stampFor(-600)]],
    'a stamp too recent' => [fn () => [FormSpamGuard::STAMP => stampFor(1)]],
]);

it('accepts a form open at least the minimum', function () {
    Setting::set(FormSpamGuard::SETTING_MIN_SECONDS, '3');

    expect(app(FormSpamGuard::class)->passes(guardRequest([FormSpamGuard::STAMP => stampFor(3)])))->toBeTrue();
});

it('issues a stamp that reads back as the current time', function () {
    $opened = (int) Crypt::decryptString(app(FormSpamGuard::class)->stamp());

    expect($opened)->toBeGreaterThanOrEqual(time() - 2)
        ->and($opened)->toBeLessThanOrEqual(time());
});

// ---------------------------------------------------------------------------
// The setting
// ---------------------------------------------------------------------------

it('lets an administrator set the minimum, within bounds', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.settings.general'))
        ->assertOk()
        ->assertSee('name="FormGuardMinSeconds"', false);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.settings.general.update'), ['FormGuardMinSeconds' => '4'])
        ->assertSessionHasNoErrors();
    expect(app(FormSpamGuard::class)->minSeconds())->toBe(4);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.settings.general.update'), ['FormGuardMinSeconds' => '600'])
        ->assertSessionHasErrors('FormGuardMinSeconds');
    expect(app(FormSpamGuard::class)->minSeconds())->toBe(4);
});

it('carries the settings strings in every locale the admin area ships complete', function (string $locale) {
    foreach (['form_guard', 'form_guard_min_seconds', 'form_guard_hint'] as $key) {
        expect(trans("admin.settings.{$key}", [], $locale))
            ->not->toBe("admin.settings.{$key}")
            ->not->toBe(trans("admin.settings.{$key}", [], 'en'));
    }
})->with(['de', 'pl', 'tr', 'zh']);
