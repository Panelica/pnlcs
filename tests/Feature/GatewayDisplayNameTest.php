<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\GatewaySettings;
use App\Models\Invoice;

/*
 * A gateway's name as the customer reads it (issue #522).
 *
 * The label came from messages.payment_method.<gateway>, so an operator who
 * sells through "Stripe" under their own brand could only change it by editing
 * a translation - per language, in the translation editor, nowhere near the
 * gateway's own settings. It is a field on the gateway card now, one name for
 * every language because it is a brand rather than a translation, and an empty
 * value is the translated name again.
 */

function gatewayNameAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

it('shows the stored display name wherever the gateway is named', function () {
    GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => 'display_name'], ['value' => 'Pay by bank (Acme)']);

    expect(payment_method_label('banktransfer'))->toBe('Pay by bank (Acme)');
});

it('falls back to the translation when the name is empty', function () {
    GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => 'display_name'], ['value' => '   ']);

    expect(payment_method_label('banktransfer'))->toBe(__('messages.payment_method.banktransfer'));
});

it('saves the display name from the gateway card and offers the fallback as the placeholder', function () {
    $admin = gatewayNameAdmin();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.gateways.settings.update', 'banktransfer'), [
            'active' => '1',
            'settings' => ['display_name' => 'Bank Transfer (EU)'],
        ])
        ->assertRedirect();

    expect(GatewaySettings::where('gateway', 'banktransfer')->where('setting', 'display_name')->value('value'))
        ->toBe('Bank Transfer (EU)');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.gateways'))
        ->assertOk()
        ->assertSee('name="settings[display_name]"', false)
        ->assertSee('value="Bank Transfer (EU)"', false)
        ->assertSee(e(__('admin.gateways.display_name')), false);
});

it('names the renamed gateway on an invoice the customer reads', function () {
    GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => 'display_name'], ['value' => 'Acme Bank']);

    $client = Client::factory()->create();
    $invoice = Invoice::factory()->create([
        'client_id' => $client->id,
        'status' => 'paid',
        'payment_method' => 'banktransfer',
    ]);

    expect(payment_method_label($invoice->fresh()->payment_method))->toBe('Acme Bank');
});

/*
 * gateway_settings.value is TEXT and the settings sanitiser bounds a key's
 * shape but not a value's length, so the bound lives where the value becomes
 * customer-facing text. Measured by removing the mb_substr(): this goes red
 * with the whole 400 characters on the invoice.
 */
it('cuts an overlong name down to what an invoice line holds', function () {
    GatewaySettings::updateOrCreate(
        ['gateway' => 'banktransfer', 'setting' => 'display_name'],
        ['value' => str_repeat('A', 400)]
    );

    expect(payment_method_label('banktransfer'))->toBe(str_repeat('A', PNLCS_MAX_GATEWAY_DISPLAY_NAME))
        ->and(mb_strlen(payment_method_label('banktransfer')))->toBe(60);
});
