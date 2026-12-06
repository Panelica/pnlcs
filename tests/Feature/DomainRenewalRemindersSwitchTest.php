<?php

use App\Mail\DomainRenewalReminderMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Setting;
use Illuminate\Support\Facades\Mail;

/*
 * The domain renewal reminders can be switched off (DomainRenewalReminders),
 * for a shop whose renewals reach the customer another way. On unless saved
 * off, so every installation keeps sending them.
 */

function switchReminderDomain(int $daysUntilExpiry): Domain
{
    return Domain::factory()->create([
        'client_id' => Client::factory()->create(['email' => 'owner'.uniqid().'@example.test'])->id,
        'domain' => 'expiring'.uniqid().'.com',
        'status' => 'active',
        'expiry_date' => now()->addDays($daysUntilExpiry)->toDateString(),
        'renewal_reminder_stage' => null,
    ]);
}

test('no reminder goes out while the shop has them switched off', function () {
    Mail::fake();
    Setting::set('DomainRenewalReminders', '0');
    $domain = switchReminderDomain(10);

    $this->artisan('pnlcs:domain-renewal-reminders')->expectsOutputToContain('switched off')->assertSuccessful();

    Mail::assertNothingQueued();
    expect($domain->fresh()->renewal_reminder_stage)->toBeNull();
});

test('the reminders go out as before when the setting was never saved', function () {
    Mail::fake();
    switchReminderDomain(10);

    $this->artisan('pnlcs:domain-renewal-reminders')->assertSuccessful();

    Mail::assertQueued(DomainRenewalReminderMail::class, 1);
});

test('the switch is on the domains tab of the general settings and is saved from there', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))
        ->assertOk()->assertSee('name="DomainRenewalReminders" value="1" checked', false);
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['DomainRenewalReminders' => '0'])
        ->assertSessionHasNoErrors();

    expect(Setting::get('DomainRenewalReminders'))->toBe('0');
});
