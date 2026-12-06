<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\Setting;
use Modules\Gateways\BankTransfer\BankTransferModule;

/*
 * What a customer copies into a bank transfer description: the short code
 * (prefix + invoice id), or, where the invoice numbers are already short,
 * the invoice number itself - one code on the invoice and in the transfer.
 */

it('keeps the short code by default', function () {
    $invoice = Invoice::factory()->create(['invoice_num' => 'F270001']);

    expect(payment_ref($invoice))->toBe('INV'.$invoice->id);
});

it('gives the invoice number when the reference is set to it', function () {
    Setting::set('PaymentReferenceSource', 'number', 'general');
    $invoice = Invoice::factory()->create(['invoice_num' => 'F270001']);

    expect(payment_ref($invoice))->toBe('F270001');
});

it('shows the invoice number as the reference in the bank transfer instructions', function () {
    Setting::set('PaymentReferenceSource', 'number', 'general');
    foreach (['active' => '1', 'account_name' => 'Example Hosting Ltd', 'bank_active' => '1', 'bank_name' => 'Example Bank', 'bank_currency' => 'EUR', 'iban' => 'DE89370400440532013000'] as $setting => $value) {
        GatewaySettings::updateOrCreate(['gateway' => 'banktransfer', 'setting' => $setting], ['value' => $value]);
    }
    $invoice = Invoice::factory()->create(['invoice_num' => 'F270001', 'total' => 120, 'subtotal' => 120]);

    $form = app(BankTransferModule::class)->getPaymentForm($invoice);

    expect($form)->toContain('<strong>F270001</strong>')
        ->not->toContain('INV'.$invoice->id);
});

it('is chosen on the general settings page, and nothing else is accepted', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))
        ->assertOk()->assertSee('name="PaymentReferenceSource"', false);
    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['PaymentReferenceSource' => 'number'])
        ->assertSessionHasNoErrors();
    expect(Setting::get('PaymentReferenceSource'))->toBe('number');

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['PaymentReferenceSource' => 'iban'])
        ->assertSessionHasErrors('PaymentReferenceSource');
    expect(Setting::get('PaymentReferenceSource'))->toBe('number');
});
