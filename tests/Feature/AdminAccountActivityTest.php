<?php

use App\Models\Admin;
use App\Models\AdminActivity;
use App\Models\AdminRole;
use App\Models\Language;
use Illuminate\Support\Facades\Hash;

function activityAdmin(array $attributes = []): Admin
{
    Language::updateOrCreate(['code' => 'en'], [
        'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr',
        'is_active' => true, 'is_default' => true, 'sort_order' => 1, 'translation_progress' => 100,
    ]);

    return Admin::factory()->create($attributes + [
        'password' => Hash::make('the-admin-password'),
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        'language' => 'en',
    ]);
}

it('records a password sign-in and a sign-out', function () {
    $admin = activityAdmin();

    test()->post(route('admin.login.submit'), [
        'username' => $admin->username,
        'password' => 'the-admin-password',
    ])->assertRedirect(route('admin.dashboard'));

    test()->assertDatabaseHas('admin_activity_logs', [
        'admin_id' => $admin->id,
        'event' => AdminActivity::LOGIN,
    ]);

    test()->post(route('admin.logout'))->assertRedirect(route('admin.login'));

    test()->assertDatabaseHas('admin_activity_logs', [
        'admin_id' => $admin->id,
        'event' => AdminActivity::LOGOUT,
    ]);
});

it('records profile and password changes', function () {
    $admin = activityAdmin();

    test()->withSession(['admin_2fa_verified' => true])
        ->actingAs($admin, 'admin')
        ->post(route('admin.my-account.update'), [
            'first_name' => 'Changed',
            'last_name' => $admin->last_name,
            'email' => $admin->email,
            'signature' => '',
            'language' => 'en',
        ])->assertRedirect();

    test()->assertDatabaseHas('admin_activity_logs', [
        'admin_id' => $admin->id,
        'event' => AdminActivity::PROFILE_UPDATED,
    ]);

    test()->withSession(['admin_2fa_verified' => true])
        ->actingAs($admin, 'admin')
        ->post(route('admin.my-account.update'), [
            'first_name' => 'Changed',
            'last_name' => $admin->last_name,
            'email' => $admin->email,
            'signature' => '',
            'language' => 'en',
            'new_password' => 'a-new-admin-password',
            'new_password_confirmation' => 'a-new-admin-password',
        ])->assertRedirect();

    test()->assertDatabaseHas('admin_activity_logs', [
        'admin_id' => $admin->id,
        'event' => AdminActivity::PASSWORD_CHANGED,
    ]);
});

it('shows only the current admin activity from the last 31 days, newest first', function () {
    $admin = activityAdmin();
    $other = activityAdmin();

    AdminActivity::create([
        'admin_id' => $admin->id,
        'event' => AdminActivity::LOGIN,
        'ip_address' => '198.51.100.7',
    ])->forceFill(['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)])->saveQuietly();
    AdminActivity::create([
        'admin_id' => $admin->id,
        'event' => AdminActivity::PASSWORD_CHANGED,
        'ip_address' => '198.51.100.8',
    ])->forceFill(['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)])->saveQuietly();
    AdminActivity::create([
        'admin_id' => $other->id,
        'event' => AdminActivity::LOGIN,
        'ip_address' => '203.0.113.9',
    ])->forceFill(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()])->saveQuietly();

    $page = test()->withSession(['admin_2fa_verified' => true])
        ->actingAs($admin, 'admin')
        ->get(route('admin.my-account'))
        ->assertOk();

    $page->assertSee('account-activity-card', false)
        ->assertSee(__('admin.activity.login'))
        ->assertSee('198.51.100.7')
        ->assertDontSee(__('admin.activity.password_changed'))
        ->assertDontSee('203.0.113.9');

    $html = $page->getContent();
    expect(strpos($html, 'class="account-side"'))->toBeLessThan(strpos($html, 'account-activity-card'))
        ->and(strpos($html, 'account-activity-card'))->toBeLessThan(strpos($html, '</aside>'));
});

it('paginates the activity log', function () {
    $admin = activityAdmin();

    foreach (range(1, 12) as $i) {
        AdminActivity::create([
            'admin_id' => $admin->id,
            'event' => AdminActivity::LOGIN,
            'ip_address' => '198.51.100.'.$i,
        ])->forceFill(['created_at' => now()->subMinutes($i), 'updated_at' => now()->subMinutes($i)])->saveQuietly();
    }

    test()->withSession(['admin_2fa_verified' => true])
        ->actingAs($admin, 'admin')
        ->get(route('admin.my-account'))
        ->assertOk()
        ->assertSee('activity_page=2', false)
        ->assertDontSee('198.51.100.12');

    test()->withSession(['admin_2fa_verified' => true])
        ->actingAs($admin, 'admin')
        ->get(route('admin.my-account', ['activity_page' => 2]))
        ->assertOk()
        ->assertSee('198.51.100.11')
        ->assertSee('198.51.100.12');
});
