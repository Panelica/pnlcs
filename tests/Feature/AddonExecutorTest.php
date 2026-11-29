<?php

use App\Enums\AddonExecutionAction;
use App\Enums\AddonExecutionStatus;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\ServiceAddonExecution;
use App\Models\ServiceAddonExecutionAttempt;
use App\Services\Addons\AddonExecutionService;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Facades\Queue;
use Modules\Servers\AddonTest\AddonTestModule;

beforeEach(function () {
    config()->set('addons.fulfillment.enabled', true);
    config()->set('addons.fulfillment.test_module_enabled', true);
    Queue::fake();
    app(ModuleRegistry::class)->registerServer('addon_test', AddonTestModule::class);
});

function addonTestService(string $status = 'active', string $module = 'addon_test'): Service
{
    $client = Client::factory()->create();
    $product = Product::factory()->create(['server_type' => $module]);

    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'status' => $status,
        'module_data' => [],
    ]);
}

function addonTestProductAddon(array $config = []): ProductAddon
{
    return ProductAddon::create(array_merge([
        'name' => 'Test storage',
        'auto_fulfill' => true,
        'operation' => 'increment',
        'parameter' => 'storage_quota',
        'value' => '50',
        'unit' => 'GB',
        'options' => [],
    ], $config));
}

function addonTestServiceAddon(
    Service $service,
    ?ProductAddon $productAddon = null,
    array $overrides = []
): ServiceAddon {
    $productAddon ??= addonTestProductAddon();
    $config = $productAddon->fulfillmentConfig();

    return ServiceAddon::create(array_merge([
        'service_id' => $service->id,
        'addon_id' => $productAddon->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $config,
        'fulfillment_status' => AddonExecutionStatus::NotConfigured,
    ], $overrides));
}

it('does nothing when the fulfillment feature flag is off', function () {
    config()->set('addons.fulfillment.enabled', false);
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);

    expect(app(AddonExecutionService::class)->enqueueApply($addon))->toBeNull()
        ->and(ServiceAddonExecution::count())->toBe(0);
});

it('applies an addon through the test module and records the attempt', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);

    $execution = app(AddonExecutionService::class)->enqueueApply($addon, 'test');
    expect($execution)->not->toBeNull();

    expect(app(AddonExecutionService::class)->execute($execution))->toBeTrue();

    $execution->refresh();
    $addon->refresh();

    expect($execution->status)->toBe(AddonExecutionStatus::Completed)
        ->and($execution->attempts)->toBe(1)
        ->and($addon->fulfillment_status)->toBe(AddonExecutionStatus::Completed)
        ->and($addon->fulfilled_at)->not->toBeNull()
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0)
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(1);
});

it('keeps one execution and one effect when apply is requested twice', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $first = $executor->enqueueApply($addon, 'first');
    $executor->execute($first);
    $second = $executor->enqueueApply($addon, 'second');

    expect($second->id)->toBe($first->id)
        ->and(ServiceAddonExecution::count())->toBe(1)
        ->and($executor->execute($second->fresh()))->toBeFalse()
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $first->id)->count())->toBe(1);
});

it('rejects an invalid numeric value before calling the module', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['value' => 'not-a-number']);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Failed)
        ->and($execution->fresh()->result_message)->toContain('value')
        ->and($service->fresh()->module_data)->toBe([]);
});

it('rejects a service and addon owned by different clients', function () {
    $service = addonTestService();
    $otherClient = Client::factory()->create();
    $addon = addonTestServiceAddon($service, null, ['client_id' => $otherClient->id]);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Failed)
        ->and($execution->fresh()->result_message)->toContain('client');
});

it('marks a module without the addon contract as unsupported', function () {
    $service = addonTestService('active', 'custom');
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Unsupported);
});

it('retries a transient module failure with a new attempt record', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'fail_once']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Retry)
        ->and($execution->fresh()->attempts)->toBe(1)
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(1);

    expect($executor->retry($execution->fresh()))->toBeTrue();

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($execution->fresh()->attempts)->toBe(2)
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(2);
});

it('does not retry a permanent module failure', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'fail_permanent']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Failed)
        ->and($execution->fresh()->attempts)->toBe(1);
});

it('removes a completed addon and marks the technical status cancelled', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $apply = $executor->enqueueApply($addon);
    $executor->execute($apply);
    $remove = $executor->enqueueRemoval($addon->fresh());
    $executor->execute($remove);

    expect($remove->fresh()->action)->toBe(AddonExecutionAction::Remove)
        ->and($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($addon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::Cancelled)
        ->and($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota');
});

it('turns a refused removal into manual_required and keeps the effect', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'refuse_remove']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $apply = $executor->enqueueApply($addon);
    $executor->execute($apply);
    $remove = $executor->enqueueRemoval($addon->fresh());
    $executor->execute($remove);

    expect($remove->fresh()->status)->toBe(AddonExecutionStatus::ManualRequired)
        ->and($addon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::ManualRequired)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0);
});

it('does not execute a completed execution twice and refuses retry of completed', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($executor->execute($execution->fresh()))->toBeFalse()
        ->and($executor->retry($execution->fresh()))->toBeFalse()
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(1);
});

it('does not enqueue an addon without a fulfillment snapshot', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon();
    $addon = addonTestServiceAddon($service, $productAddon, ['fulfillment_config' => null]);

    expect(app(AddonExecutionService::class)->enqueueApply($addon))->toBeNull()
        ->and(ServiceAddonExecution::count())->toBe(0);
});

it('rejects an unsupported parameter before calling the module', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['parameter' => 'not_supported']);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Unsupported)
        ->and($service->fresh()->module_data)->toBe([]);
});

it('rejects a unit that does not match the module capability', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['unit' => 'MB']);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Failed)
        ->and($service->fresh()->module_data)->toBe([]);
});

it('records a failed attempt with its error', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['value' => 'bad']);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    $attempt = ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->firstOrFail();

    expect($attempt->attempt_no)->toBe(1)
        ->and($attempt->status)->toBe(AddonExecutionStatus::Failed)
        ->and($attempt->error)->not->toBeNull()
        ->and($attempt->started_at)->not->toBeNull()
        ->and($attempt->finished_at)->not->toBeNull();
});

it('processes a due execution from the scheduler command', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);

    $this->artisan('pnlcs:addon-executions:process', ['--id' => $execution->id])
        ->assertSuccessful();

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
});

it('refuses the test module when its configuration is disabled', function () {
    config()->set('addons.fulfillment.test_module_enabled', false);

    expect(fn () => (new AddonTestModule)->addonCapabilities())
        ->toThrow(RuntimeException::class);
});


it('removes using the applied configuration snapshot, not a later edit', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $apply = $executor->enqueueApply($addon);
    $executor->execute($apply);

    $addon->update([
        'fulfillment_config' => [
            'operation' => 'set',
            'parameter' => 'storage_quota',
            'value' => '999',
            'unit' => 'GB',
            'options' => [],
            'auto_fulfill' => true,
        ],
    ]);

    $remove = $executor->enqueueRemoval($addon->fresh());
    $executor->execute($remove);

    expect($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and(data_get($remove->fresh()->request_payload, 'configuration.value'))->toBe('50')
        ->and($service->fresh()->module_data['addon_test']['state'])->not->toHaveKey('storage_quota');
});
