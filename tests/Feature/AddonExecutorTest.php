<?php

use App\Enums\AddonExecutionAction;
use App\Enums\AddonExecutionStatus;
use App\Exceptions\AddonModuleUnavailableException;
use App\Jobs\ExecuteServiceAddonJob;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\ServiceAddonExecution;
use App\Models\ServiceAddonExecutionAttempt;
use App\Services\Addons\AddonExecutionService;
use App\Services\Module\ModuleRegistry;
use App\Support\Addons\AddonInstruction;
use Illuminate\Support\Facades\Log;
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
    Queue::assertNothingPushed();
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

it('does not run an add-on set up for another module', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service, addonTestProductAddon(['fulfillment_module' => 'panelica']));
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Unsupported)
        ->and($execution->fresh()->result_message)->toContain('panelica')
        ->and($service->fresh()->module_data['addon_test']['state']['storage_quota'] ?? null)->toBeNull();
});

it('runs an add-on set up for the service module, whatever the case', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service, addonTestProductAddon(['fulfillment_module' => 'Addon_Test']));
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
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
        ->toThrow(AddonModuleUnavailableException::class);
});

it('marks an unavailable test module as unsupported instead of retrying', function () {
    config()->set('addons.fulfillment.test_module_enabled', false);
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Unsupported)
        ->and($execution->fresh()->attempts)->toBe(1);
});

it('rejects a configuration containing a secret before creating an execution', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['nested' => ['password' => 'very-secret']]]);
    $addon = addonTestServiceAddon($service, $productAddon);

    expect(fn () => app(AddonExecutionService::class)->enqueueApply($addon))
        ->toThrow(InvalidArgumentException::class);

    expect(ServiceAddonExecution::count())->toBe(0);
});

it('redacts secrets from response payloads and messages', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'secret_response']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    $execution->refresh();

    expect($execution->status)->toBe(AddonExecutionStatus::Completed)
        ->and($execution->response_payload['token'])->toBe('[redacted]')
        ->and($execution->response_payload['nested']['password'])->toBe('[redacted]')
        ->and($execution->result_message)->not->toContain('super-secret-token');
});

it('keeps previous attempts and records retry results separately', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'fail_once']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);
    $executor->retry($execution->fresh());

    $attempts = ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->orderBy('attempt_no')->get();

    expect($attempts)->toHaveCount(2)
        ->and($attempts[0]->attempt_no)->toBe(1)
        ->and($attempts[0]->status)->toBe(AddonExecutionStatus::Retry)
        ->and($attempts[0]->error)->not->toBeNull()
        ->and($attempts[1]->attempt_no)->toBe(2)
        ->and($attempts[1]->status)->toBe(AddonExecutionStatus::Completed)
        ->and($attempts[1]->error)->toBeNull()
        ->and($attempts[0]->request_payload)->not->toBeNull()
        ->and($attempts[1]->request_payload)->not->toBeNull();
});

it('uses 5, 10 and 20 minute backoff for transient failures', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon([
        'options' => ['simulate' => 'fail_attempts', 'fail_attempts' => 3],
    ]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);

    foreach ([5, 10, 20] as $minutes) {
        $executor->execute($execution->fresh());
        $available = $execution->fresh()->available_at;

        expect(abs(now()->diffInMinutes($available)) >= $minutes - 1)->toBeTrue()
            ->and(abs(now()->diffInMinutes($available)) <= $minutes + 1)->toBeTrue();

        $execution->fresh()->update([
            'status' => AddonExecutionStatus::Retry,
            'available_at' => now(),
        ]);
    }

    $executor->execute($execution->fresh());

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
});

it('can retry a failed execution without creating another execution', function () {
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'fail_once']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);
    $execution->update(['status' => AddonExecutionStatus::Failed]);

    expect($executor->retry($execution->fresh()))->toBeTrue()
        ->and(ServiceAddonExecution::count())->toBe(1)
        ->and($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
});

it('reclaims stale processing and replays it idempotently', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);

    $execution->update([
        'status' => AddonExecutionStatus::Processing,
        'claim_token' => 'old-claim-token',
        'started_at' => now()->subMinutes(20),
        'attempts' => 1,
    ]);

    $oldAttempt = ServiceAddonExecutionAttempt::create([
        'execution_id' => $execution->id,
        'attempt_no' => 1,
        'status' => AddonExecutionStatus::Processing,
        'request_payload' => $execution->request_payload,
        'started_at' => now()->subMinutes(20),
    ]);

    $instruction = new AddonInstruction(
        executionId: $execution->id,
        serviceAddonId: $addon->id,
        operation: 'increment',
        parameter: 'storage_quota',
        value: '50',
        unit: 'GB',
        options: [],
        configurationHash: data_get($execution->request_payload, 'configuration_hash', ''),
    );

    app(AddonTestModule::class)->applyAddon($service, $instruction);

    $this->artisan('pnlcs:addon-executions:process', ['--id' => $execution->id])
        ->assertSuccessful();

    $execution->refresh();

    expect($execution->status)->toBe(AddonExecutionStatus::Completed)
        ->and($execution->attempts)->toBe(2)
        ->and((float) $service->fresh()->module_data['addon_test']['state']['storage_quota'])->toBe(50.0)
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(2)
        ->and($oldAttempt->fresh()->status)->toBe(AddonExecutionStatus::Cancelled);
});

it('does not let an old worker overwrite a newer result', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);
    $execution->refresh();

    $finish = new ReflectionMethod($executor, 'finish');
    $finish->setAccessible(true);

    $written = $finish->invoke(
        $executor,
        $execution,
        AddonExecutionStatus::Failed,
        null,
        'old worker result',
        null,
        null,
        'old-claim-token'
    );

    expect($written)->toBeFalse()
        ->and($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($execution->fresh()->attempts)->toBe(1);
});

it('does not execute completed from job or scheduler', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    (new ExecuteServiceAddonJob($execution->id))->handle($executor);
    $this->artisan('pnlcs:addon-executions:process', ['--id' => $execution->id])
        ->assertSuccessful();

    expect($execution->fresh()->attempts)->toBe(1)
        ->and($executor->retry($execution->fresh()))->toBeFalse();
});

it('keeps execution and attempt history when the addon or service is removed', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    $addon->delete();

    expect($execution->fresh()->service_addon_id)->toBeNull()
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->exists())->toBeTrue();

    $service->delete();

    expect($execution->fresh()->service_id)->toBeNull()
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->exists())->toBeTrue();

    $execution->delete();

    expect(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->exists())->toBeFalse();
});

it('keeps pending executions while the feature flag is off and resumes them', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);

    config()->set('addons.fulfillment.enabled', false);
    expect($executor->execute($execution))->toBeFalse()
        ->and($execution->fresh()->status)->toBe(AddonExecutionStatus::Pending)
        ->and($addon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::NotConfigured);

    config()->set('addons.fulfillment.enabled', true);
    $this->artisan('pnlcs:addon-executions:process', ['--id' => $execution->id])
        ->assertSuccessful();

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Completed);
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

it('redacts secrets from exception logs', function () {
    Log::spy();
    $service = addonTestService();
    $productAddon = addonTestProductAddon(['options' => ['simulate' => 'throw_exception']]);
    $addon = addonTestServiceAddon($service, $productAddon);
    $executor = app(AddonExecutionService::class);

    $execution = $executor->enqueueApply($addon);
    $executor->execute($execution);

    expect($execution->fresh()->status)->toBe(AddonExecutionStatus::Retry)
        ->and($execution->fresh()->result_message)->not->toContain('super-secret-token');

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context): bool => ! str_contains(json_encode($context), 'super-secret-token')
    );
});

it('allows only one of two workers to claim the same pending execution', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);

    $first = app(AddonExecutionService::class)->execute($execution->fresh());
    $second = app(AddonExecutionService::class)->execute($execution->fresh());

    expect([$first, $second])->toContain(true)
        ->and([$first, $second])->toContain(false)
        ->and($execution->fresh()->attempts)->toBe(1)
        ->and(ServiceAddonExecutionAttempt::where('execution_id', $execution->id)->count())->toBe(1);
});

it('does not auto-resume a failed execution from enqueueApply', function () {
    $service = addonTestService();
    $addon = addonTestServiceAddon($service);
    $executor = app(AddonExecutionService::class);
    $execution = $executor->enqueueApply($addon);
    $execution->update(['status' => AddonExecutionStatus::Failed]);

    /*
     * The fake is reset first, so this asserts what the name says - the second
     * call enqueues nothing - without depending on what the first call's
     * DB::afterCommit did. Measured here: that callback DOES run inside the
     * test transaction, the first job reaches the fake, and asserting nothing
     * was ever pushed therefore failed on behaviour that is correct. Resetting
     * passes whether the callback defers or not.
     */
    Queue::fake();

    $again = $executor->enqueueApply($addon);

    expect($again->id)->toBe($execution->id)
        ->and($again->status)->toBe(AddonExecutionStatus::Failed);

    Queue::assertNothingPushed();
});
