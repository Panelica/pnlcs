<?php

use App\Http\Controllers\Client\EmailVerificationController;
use App\Mail\AccountSignupMail;
use App\Mail\EmailVerificationMail;
use App\Mail\PasswordResetMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ApiCredential;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * Bots type a stranger's address into the sign-up form, then into the reset
 * form, then open a ticket: four mails for somebody who never heard of the
 * shop, from the shop's own domain. While a sign-up's address is unproven it
 * gets the verification mail and nothing else; the welcome follows the
 * verification.
 */

function usmSignUp(object $test, string $email = 'ada@example.test'): User
{
    $test->post(route('client.register.submit'), [
        'first_name' => 'Ada', 'last_name' => 'Lovelace',
        'email' => $email,
        'password' => 'secret-enough', 'password_confirmation' => 'secret-enough',
        'address1' => '1 Test Street', 'city' => 'Istanbul', 'postcode' => '34000', 'country' => 'TR',
        'tos' => '1',
    ]);
    auth()->logout();

    return User::where('email', $email)->firstOrFail();
}

function usmVerify(object $test, User $user): void
{
    $test->get(EmailVerificationController::verificationUrl($user));
}

test('an unproven sign-up is sent the verification mail and no welcome', function () {
    Mail::fake();

    $user = usmSignUp($this);

    Mail::assertSent(EmailVerificationMail::class, 1);
    Mail::assertNotQueued(AccountSignupMail::class);
    expect($user->signup_verification_pending)->toBeTrue();
});

test('the welcome goes out once the address is verified, and only once', function () {
    Mail::fake();
    $user = usmSignUp($this);

    usmVerify($this, $user);

    Mail::assertQueued(AccountSignupMail::class, 1);
    expect($user->fresh()->signup_verification_pending)->toBeFalse();

    // A later change of address asks for a new verification; that one is not
    // a sign-up and brings no second welcome.
    $user->fresh()->forceFill(['email' => 'ada.new@example.test', 'email_verified_at' => null])->save();
    usmVerify($this, $user->fresh());

    Mail::assertQueued(AccountSignupMail::class, 1);
});

test('with verification switched off the welcome goes out at sign-up as before', function () {
    Setting::set('EmailVerificationRequired', '0');
    Mail::fake();

    $user = usmSignUp($this);

    Mail::assertQueued(AccountSignupMail::class, 1);
    expect($user->signup_verification_pending)->toBeFalse();
});

test('the reset form mails an unproven sign-up once a day at most, and the reset link proves it', function () {
    Mail::fake();
    $user = usmSignUp($this);

    $this->post(route('client.password.email'), ['email' => $user->email])->assertSessionHas('success');
    Mail::assertNotSent(PasswordResetMail::class);

    $this->travel(25)->hours();
    $this->post(route('client.password.email'), ['email' => $user->email]);
    $this->post(route('client.password.email'), ['email' => $user->email]);
    Mail::assertSent(PasswordResetMail::class, 1);

    // Setting the password from that link proves the address: the welcome follows.
    $token = Str::random(64);
    DB::table('password_reset_tokens')->updateOrInsert(
        ['email' => $user->email],
        ['token' => Hash::make($token), 'created_at' => now()]
    );
    $this->post(route('client.password.update.reset'), [
        'token' => $token, 'email' => $user->email,
        'password' => 'another-secret-1', 'password_confirmation' => 'another-secret-1',
    ])->assertRedirect(route('client.login'));

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    Mail::assertQueued(AccountSignupMail::class, 1);
});

test('a login staff opened keeps the reset link it sets its password from', function () {
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => null]);

    $this->post(route('client.password.email'), ['email' => $user->email]);
    $this->post(route('client.password.email'), ['email' => $user->email]);

    Mail::assertSent(PasswordResetMail::class, 2);
});

test('an unproven address cannot open a ticket; a verified one can', function () {
    $user = User::factory()->create(['email_verified_at' => null]);
    $client = Client::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);

    $this->actingAs($user)->get(route('client.tickets.create'))
        ->assertRedirect(route('client.verification.notice'));
    $this->actingAs($user)->post(route('client.tickets.store'), ['subject' => 'Hello', 'message' => 'Text'])
        ->assertRedirect(route('client.verification.notice'))
        ->assertSessionHas('warning', __('client.email_verify.needed_for_ticket'));
    expect(Ticket::where('client_id', $client->id)->count())->toBe(0);

    $user->markEmailAsVerified();
    $this->actingAs($user)->get(route('client.tickets.create'))->assertOk();
});

test('signed in with an unproven address, the contact form opens no ticket either', function () {
    Mail::fake();
    $department = TicketDepartment::create(['name' => 'Sales', 'email' => 'sales@example.com', 'hidden' => false]);
    $user = User::factory()->create(['email_verified_at' => null]);
    $client = Client::factory()->create();
    $user->clients()->attach($client->id, ['owner' => true]);
    $form = [
        'name' => 'Ada Lovelace', 'email' => 'stranger@example.test', 'department_id' => $department->id,
        'subject' => 'Hello', 'message' => 'Text',
    ];

    $this->actingAs($user)->post(route('client.contact.submit'), $form)
        ->assertRedirect(route('client.verification.notice'))
        ->assertSessionHas('warning', __('client.email_verify.needed_for_ticket'));
    expect(Ticket::count())->toBe(0);
    Mail::assertNothingOutgoing();

    auth()->logout();
    $this->post(route('client.contact.submit'), $form)->assertRedirect();
    expect(Ticket::whereNull('client_id')->count())->toBe(1);
});

// The API is staff opening an account, like the admin form: it sends no
// verification mail, so holding the welcome back for one left the customer
// with no mail at all.
test('an account staff open through the API with a password gets its welcome at once', function () {
    Mail::fake();
    $admin = Admin::factory()->create([
        'role_id' => AdminRole::factory()->create(['is_full_admin' => true])->id,
    ]);
    $secret = Str::random(64);
    $credential = ApiCredential::create([
        'admin_id' => $admin->id, 'identifier' => Str::random(32),
        'secret' => ApiCredential::hashSecret($secret), 'description' => 'test', 'active' => true,
    ]);

    $this->postJson('/api/v1/addclient', [
        'api_key' => $credential->identifier, 'api_secret' => $secret,
        'firstname' => 'Grace', 'lastname' => 'Hopper', 'email' => 'grace@example.test',
        'password2' => 'secret-enough',
    ])->assertOk();

    Mail::assertQueued(AccountSignupMail::class, 1);
    Mail::assertNotSent(EmailVerificationMail::class);
    expect(User::where('email', 'grace@example.test')->firstOrFail()->signup_verification_pending)->toBeFalse();
});
