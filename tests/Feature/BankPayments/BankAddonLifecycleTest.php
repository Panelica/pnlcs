<?php

use App\Models\Admin;
use App\Models\Setting;
use App\Providers\AddonServiceProvider;
use App\Services\AddonManager;
use Modules\Addons\BankPayments\BankPaymentsModule;

beforeEach(fn () => ensureBankPaymentsTables());

function bootBankPaymentsAddon(): void
{
    Setting::set('addon_bank_payments_active', '1', 'addons');
    app()->forgetInstance(AddonManager::class);
    (new AddonServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
}

it('discovers the addon through the addon manager', function () {
    app()->forgetInstance(AddonManager::class);
    $manager = app(AddonManager::class);

    expect($manager->find('bank_payments'))->toBeInstanceOf(BankPaymentsModule::class);
});

it('can be activated once its tables exist', function () {
    Setting::set('addon_bank_payments_active', '0', 'addons');
    app()->forgetInstance(AddonManager::class);

    $result = app(AddonManager::class)->activate('bank_payments');

    expect($result['success'])->toBeTrue()
        ->and(app(AddonManager::class)->isActive('bank_payments'))->toBeTrue();
});

it('provides its admin page and billing link while active', function () {
    bootBankPaymentsAddon();
    app()->setLocale('pl');

    $admin = Admin::factory()->create(['language' => 'pl']);

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.bank-payments.index'));

    $response->assertOk()
        ->assertSee('Płatności bankowe')
        ->assertSee('href="'.route('admin.bank-payments.index').'"', false);

    $module = app(AddonManager::class)->find('bank_payments');
    $items = app(AddonManager::class)->getAdminMenuItems();

    expect($module->sidebar())->toBe([])
        ->and($items)->toHaveKey('billing')
        ->and($items)->not->toHaveKey('extensions')
        ->and($items['billing'][0]['url'])->toBe(route('admin.bank-payments.index'));
});


it('describes e-mail and statement formats in the add-on description', function () {
    bootBankPaymentsAddon();

    app()->setLocale('pl');
    expect(__('bank-payments::addon.description'))
        ->toContain('e-mail')
        ->toContain('CSV')
        ->toContain('MT940')
        ->toContain('CAMT.053');

    app()->setLocale('en');
    expect(__('bank-payments::addon.description'))
        ->toContain('e-mail')
        ->toContain('CSV')
        ->toContain('MT940')
        ->toContain('CAMT.053');

    foreach (['de', 'tr', 'zh'] as $locale) {
        app()->setLocale($locale);
        expect(__('bank-payments::addon.description'))
            ->toContain('CSV')
            ->toContain('MT940')
            ->toContain('CAMT.053');
    }
});

it('names the mode it runs in and shows the test notice only in test mode', function () {
    bootBankPaymentsAddon();
    $admin = Admin::factory()->create();

    \App\Models\AddonSetting::setSetting('bank_payments', 'mode', 'auto');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.bank-payments.index'))
        ->assertOk()
        ->assertSee(__('bank-payments::settings.mode_auto'))
        ->assertDontSee(__('bank-payments::settings.mode_test'))
        ->assertDontSee(__('bank-payments::dashboard.test_mode_notice'));

    \App\Models\AddonSetting::setSetting('bank_payments', 'mode', 'test');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.bank-payments.index'))
        ->assertOk()
        ->assertSee(__('bank-payments::settings.mode_test'))
        ->assertSee(__('bank-payments::dashboard.test_mode_notice'));
});

it('answers its upgrade in the admin language', function () {
    app()->setLocale('en');

    $result = app(AddonManager::class)->find('bank_payments')->upgrade('1.0.0');

    expect($result['message'])->toBe('Upgraded from 1.0.0.');
});
