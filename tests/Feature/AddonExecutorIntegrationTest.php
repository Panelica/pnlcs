<?php

use App\Enums\AddonExecutionStatus;
use App\Events\InvoicePaid;
use App\Events\ServiceActivated;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\ServiceAddonExecution;
use App\Services\Addons\AddonExecutionService;
use App\Services\AddonService;
use App\Services\Module\ModuleRegistry;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Support\Addons\AddonInstruction;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Modules\Servers\AddonTest\AddonTestModule;

beforeEach(function () {
    config()->set('addons.fulfillment.enabled', true);
    config()->set('addons.fulfillment.test_module_enabled', true);
    Queue::fake();
    app(ModuleRegistry::class)->registerServer('addon_test', AddonTestModule::class);
});

function aeCurrency(): Currency
{
    return Currency::where('is_default', true)->first()
        ?? Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'rate' => 1, 'is_default' => true]);
}

function aeProduct(): Product
{
    return Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id,
        'server_type' => 'addon_test',
        'auto_setup' => 'payment',
        'hidden' => false,
        'retired' => false,
    ]);
}

function aeProductAddon(Product $product, array $overrides = []): ProductAddon
{
    $currency = aeCurrency();
    $addon = ProductAddon::create(array_merge([
        'name' => 'Mail storage 50 GB',
        'packages' => (string) $product->id,
        'hidden' => false,
        'retired' => false,
        'tax' => false,
        'fulfillment_module' => 'addon_test',
        'operation' => 'increment',
        'parameter' => 'storage_quota',
        'value' => '50',
        'unit' => 'GB',
        'options' => [],
        'auto_fulfill' => true,
    ], $overrides));

    Pricing::updateOrCreate(
        ['type' => ProductAddon::PRICING_TYPE, 'rel_id' => $addon->id, 'currency_id' => $currency->id],
        ['monthly' => 10, 'annually' => 100]
    );

    return $addon;
}

function aeService(Product $product, string $status = 'active'): Service
{
    return Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => $product->id,
        'status' => $status,
        'billing_cycle' => 'Monthly',
        'next_due_date' => now()->addMonth(),
        'module_data' => [],
    ]);
}

function aeAdmin(): Admin
{
    return Admin::factory()->create([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
    ]);
}

it('snapshots the add-on configuration when the basket attaches it to a service', function () {
    $product = aeProduct();
    $addon = aeProductAddon($product);
    $service = aeService($product);

    $instance = app(AddonService::class)->attachToService($service, [[
        'addon_id' => $addon->id,
        'price' => 10,
    ]])[0];

    expect($instance->fulfillment_config['operation'])->toBe('increment')
        ->and($instance->fulfillment_config['parameter'])->toBe('storage_quota')
        ->and($instance->fulfillment_config['auto_fulfill'])->toBeTrue();
});

it('snapshots the add-on configuration when the instance is created', function () {
    $product = aeProduct();
    $addon = aeProductAddon($product);
    $service = aeService($product);

    $instance = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addon->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'pending',
        'fulfillment_config' => $addon->fulfillmentConfig(),
    ]);

    $addon->update(['value' => '999', 'parameter' => 'changed']);

    expect($instance->fresh()->fulfillment_config['value'])->toBe('50')
        ->and($instance->fresh()->fulfillment_config['parameter'])->toBe('storage_quota');
});

it('runs the first activation after payment and does not repeat it on renewal or a repeated event', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);

    ['addon' => $serviceAddon, 'invoice' => $invoice] = app(AddonService::class)->purchaseForService($service, $addonDefinition);

    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'AE-PAY-1', (float) $invoice->total);

    $serviceAddon->refresh();
    $execution = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->firstOrFail();

    expect($serviceAddon->status)->toBe('active')
        ->and($execution->status)->toBe(AddonExecutionStatus::Pending)
        ->and($execution->operation)->toBe('increment');

    app(AddonExecutionService::class)->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0);

    // A repeated payment event and a renewal invoice must not re-apply it.
    event(new InvoicePaid($invoice->fresh()));
    $renewal = Invoice::factory()->paid()->create(['client_id' => $service->client_id]);
    InvoiceItem::create([
        'invoice_id' => $renewal->id,
        'client_id' => $service->client_id,
        'type' => 'Addon',
        'rel_id' => $serviceAddon->id,
        'description' => 'Renewal',
        'qty' => 1,
        'amount' => 10,
    ]);
    event(new InvoicePaid($renewal));

    expect(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(1)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0);
});

it('does not fulfil when the feature flag is off but leaves billing untouched', function () {
    config()->set('addons.fulfillment.enabled', false);
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);

    ['addon' => $serviceAddon, 'invoice' => $invoice] = app(AddonService::class)->purchaseForService($service, $addonDefinition);
    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'AE-PAY-OFF', (float) $invoice->total);

    expect($serviceAddon->fresh()->status)->toBe('active')
        ->and(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(0);
});

it('does not fulfil a billing-only add-on', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, [
        'operation' => null,
        'parameter' => null,
        'value' => null,
        'unit' => null,
        'auto_fulfill' => false,
    ]);
    $service = aeService($product);

    ['addon' => $serviceAddon, 'invoice' => $invoice] = app(AddonService::class)->purchaseForService($service, $addonDefinition);
    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'AE-PAY-NO-TECH', (float) $invoice->total);

    expect($serviceAddon->fresh()->status)->toBe('active')
        ->and($serviceAddon->fresh()->fulfillment_config)->toBeNull()
        ->and(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(0);
});

it('queues activation after a service becomes active', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product, 'pending');
    $invoice = Invoice::factory()->paid()->create(['client_id' => $service->client_id]);

    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $order = Order::factory()->create(['client_id' => $service->client_id, 'invoice_id' => $invoice->id, 'status' => 'pending']);
    $serviceAddon->update(['order_id' => $order->id]);

    $service->update(['status' => 'active']);
    event(new ServiceActivated($service->fresh()));

    expect(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->first()?->status)
        ->toBe(AddonExecutionStatus::Pending);
});

it('cancels billing and queues one removal after a completed apply', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    app(AddonService::class)->cancel($serviceAddon);
    app(AddonService::class)->cancel($serviceAddon->fresh());

    $removals = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)
        ->where('action', 'remove')
        ->get();

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and($removals)->toHaveCount(1)
        ->and($removals[0]->status)->toBe(AddonExecutionStatus::Pending);

    $executor->execute($removals[0]);

    expect($serviceAddon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::Cancelled)
        ->and($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota');
});

it('keeps billing cancelled when removal is refused', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, ['options' => ['simulate' => 'refuse_remove']]);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    app(AddonService::class)->cancel($serviceAddon);
    $removal = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->where('action', 'remove')->firstOrFail();
    $executor->execute($removal);

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and($removal->fresh()->status)->toBe(AddonExecutionStatus::ManualRequired)
        ->and($serviceAddon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::ManualRequired);
});

it('does not re-apply on suspend or resume', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    app(AddonService::class)->suspend($serviceAddon->fresh());
    app(AddonService::class)->resume($serviceAddon->fresh());

    expect(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(1)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0);
});

it('allows an admin to list, inspect and retry a failed execution', function () {
    $admin = aeAdmin();
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, ['options' => ['simulate' => 'fail_once']]);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($serviceAddon);
    $executor->execute($execution);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.addons.executions'))
        ->assertOk()
        ->assertSee('Mail storage 50 GB')
        ->assertSee(__('admin.addons.execution_status_retry'));

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.addons.executions', ['status' => 'retry', 'module' => 'addon_test', 'q' => 'Mail']))
        ->assertOk()
        ->assertSee('Mail storage 50 GB');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.config.addons.executions.show', $execution))
        ->assertOk()
        ->assertSee(__('admin.addons.execution_attempt_history'));

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.addons.executions.retry', $execution))
        ->assertRedirect();

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.addons.executions.retry', $execution))
        ->assertSessionHas('error');

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
});

it('shows technical fulfilment status on the service page', function () {
    $admin = aeAdmin();
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($serviceAddon);
    $executor->execute($execution);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.services.show', $service))
        ->assertOk()
        ->assertSee(__('admin.addons.fulfillment_status'))
        ->assertSee(__('admin.addons.fulfillment_history'));
});

it('saves technical fulfilment configuration on a product add-on', function () {
    $admin = aeAdmin();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.addons.store'), [
            'name' => 'Configured storage',
            'packages' => [],
            'sort_order' => 0,
            'fulfillment_module' => 'addon_test',
            'operation' => 'increment',
            'parameter' => 'storage_quota',
            'value' => '50',
            'unit' => 'GB',
            'options' => '{"simulate":"success"}',
            'auto_fulfill' => '1',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $addon = ProductAddon::where('name', 'Configured storage')->firstOrFail();

    expect($addon->operation)->toBe('increment')
        ->and($addon->parameter)->toBe('storage_quota')
        ->and($addon->value)->toBe('50')
        ->and($addon->unit)->toBe('GB')
        ->and($addon->auto_fulfill)->toBeTrue()
        ->and($addon->options)->toBe(['simulate' => 'success']);
});

it('rejects a product add-on configuration with secrets or a non-numeric value', function () {
    $admin = aeAdmin();

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.addons.store'), [
            'name' => 'Secret storage',
            'operation' => 'increment',
            'parameter' => 'storage_quota',
            'value' => '50',
            'unit' => 'GB',
            'options' => '{"password":"secret"}',
            'auto_fulfill' => '1',
        ])
        ->assertSessionHasErrors('options');

    $this->actingAs($admin, 'admin')
        ->post(route('admin.config.addons.store'), [
            'name' => 'Bad value storage',
            'operation' => 'increment',
            'parameter' => 'storage_quota',
            'value' => 'not-a-number',
            'unit' => 'GB',
            'auto_fulfill' => '1',
        ])
        ->assertSessionHasErrors('value');

    expect(ProductAddon::whereIn('name', ['Secret storage', 'Bad value storage'])->exists())->toBeFalse();
});

it('protects the execution list with the product permission', function () {
    $role = AdminRole::factory()->create(['name' => 'Executor reader', 'permissions' => ['list_tickets']]);
    $staff = Admin::factory()->create(['role_id' => $role->id]);

    $this->actingAs($staff, 'admin')
        ->get(route('admin.config.addons.executions'))
        ->assertForbidden();
});

it('does not fulfil on manual acceptance before the invoice is paid', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);

    ['addon' => $serviceAddon, 'invoice' => $invoice] = app(AddonService::class)->purchaseForService($service, $addonDefinition);
    app(OrderService::class)->acceptOrder($serviceAddon->order, true);

    expect($serviceAddon->fresh()->status)->toBe('active')
        ->and(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(0);

    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'AE-MANUAL-PAY', (float) $invoice->total);

    expect(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->first()?->status)
        ->toBe(AddonExecutionStatus::Pending);
});

it('does not queue removal for an add-on that was never fulfilled', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);

    app(AddonService::class)->cancel($serviceAddon);

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(0);
});

it('queues removal when cancellation happens during the technical apply', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, ['options' => ['simulate' => 'cancel_during_apply']]);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);

    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    $remove = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)
        ->where('action', 'remove')
        ->firstOrFail();

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and($remove->status)->toBe(AddonExecutionStatus::Pending);

    $executor->execute($remove);

    expect($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota')
        ->and($serviceAddon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::Cancelled);
});

it('queues removal when cancellation happens while an apply is waiting for retry', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, ['options' => ['simulate' => 'fail_once']]);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    expect($apply->fresh()->status)->toBe(AddonExecutionStatus::Retry);

    app(AddonService::class)->cancel($serviceAddon->fresh());

    $remove = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)
        ->where('action', 'remove')
        ->firstOrFail();

    $executor->execute($remove);

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed);
});

it('recovers a cancelled add-on left in stale processing and removes the applied effect', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($serviceAddon);

    $execution->update([
        'status' => AddonExecutionStatus::Processing,
        'claim_token' => 'stale-cancel-token',
        'started_at' => now()->subMinutes(20),
        'attempts' => 1,
    ]);

    $instruction = new AddonInstruction(
        executionId: $execution->id,
        serviceAddonId: $serviceAddon->id,
        operation: 'increment',
        parameter: 'storage_quota',
        value: '50',
        unit: 'GB',
        options: [],
        configurationHash: data_get($execution->request_payload, 'configuration_hash', ''),
    );
    app(AddonTestModule::class)->applyAddon($service, $instruction);

    app(AddonService::class)->cancel($serviceAddon->fresh());
    $this->artisan('pnlcs:addon-executions:process')->assertSuccessful();

    expect($serviceAddon->fresh()->status)->toBe('cancelled')
        ->and($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota');
});

it('does not let a secret configuration failure block payment or billing', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);

    ['addon' => $serviceAddon, 'invoice' => $invoice] = app(AddonService::class)->purchaseForService($service, $addonDefinition);
    $serviceAddon->update([
        'fulfillment_config' => array_merge($serviceAddon->fulfillment_config, [
            'options' => ['password' => 'must-not-block-billing'],
        ]),
    ]);

    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'AE-SECRET-PAY', (float) $invoice->total);

    expect($invoice->fresh()->status)->toBe('paid')
        ->and($serviceAddon->fresh()->status)->toBe('active')
        ->and(ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->count())->toBe(0);
});

it('does not store a secret technical configuration on a purchased instance', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product, ['options' => ['password' => 'secret']]);
    $service = aeService($product);

    $instance = app(AddonService::class)->attachToService($service, [[
        'addon_id' => $addonDefinition->id,
        'price' => 10,
    ]])[0];

    expect($instance->fulfillment_config)->toBeNull()
        ->and($instance->status)->toBe('pending');
});

it('queues cleanup while the feature flag is off and runs it after re-enabling', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    config()->set('addons.fulfillment.enabled', false);
    app(AddonService::class)->cancel($serviceAddon);

    $remove = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->where('action', 'remove')->firstOrFail();

    expect($remove->status)->toBe(AddonExecutionStatus::Pending)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0);

    $this->artisan('pnlcs:addon-executions:process')->assertSuccessful();
    expect($remove->fresh()->status)->toBe(AddonExecutionStatus::Pending);

    config()->set('addons.fulfillment.enabled', true);
    $this->artisan('pnlcs:addon-executions:process')->assertSuccessful();

    expect($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota');
});

it('refuses to delete a fulfilled add-on until its technical removal is complete', function () {
    $product = aeProduct();
    $addonDefinition = aeProductAddon($product);
    $service = aeService($product);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $addonDefinition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $addonDefinition->fulfillmentConfig(),
    ]);
    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);

    expect(fn () => app(AddonService::class)->delete($serviceAddon))
        ->toThrow(ValidationException::class);

    app(AddonService::class)->cancel($serviceAddon);
    $remove = ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->where('action', 'remove')->firstOrFail();
    $executor->execute($remove);

    app(AddonService::class)->delete($serviceAddon->fresh());

    expect(ServiceAddon::whereKey($serviceAddon->id)->exists())->toBeFalse();
});
