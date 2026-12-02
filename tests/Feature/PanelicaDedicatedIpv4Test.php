<?php

use App\Enums\AddonExecutionStatus;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Services\Addons\AddonExecutionService;
use App\Support\Addons\AddonInstruction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Servers\Panelica\PanelicaModule;

beforeEach(function () {
    config()->set('addons.fulfillment.enabled', true);
    Queue::fake();
});

function panelicaIpv4Server(): Server
{
    return Server::factory()->create([
        'type' => 'panelica',
        'hostname' => 'panel.ipv4.test',
        'ip_address' => '',
        'port' => 8443,
        'username' => 'admin',
        'password' => 'pk_live_key',
        'access_hash' => 'sk_live_secret',
        'active' => true,
        'disabled' => false,
    ]);
}

function panelicaIpv4Service(Server $server): Service
{
    return Service::factory()->create([
        'client_id' => Client::factory()->create()->id,
        'product_id' => Product::factory()->create([
            'group_id' => ProductGroup::factory()->create()->id,
            'server_type' => 'panelica',
        ])->id,
        'server_id' => $server->id,
        'domain' => 'ipv4.test',
        'status' => 'active',
        'module_data' => ['panelica_user_id' => 'acct-1'],
    ]);
}

function panelicaIpv4Instruction(
    int $executionId = 1,
    int $serviceAddonId = 10,
    ?int $appliedExecutionId = null
): AddonInstruction {
    return new AddonInstruction(
        executionId: $executionId,
        serviceAddonId: $serviceAddonId,
        operation: 'increment',
        parameter: 'dedicated_ipv4',
        value: 1,
        unit: null,
        options: [],
        configurationHash: 'hash',
        appliedExecutionId: $appliedExecutionId,
    );
}

/**
 * A panel with one IPv6 address, one IPv4 already assigned elsewhere and one
 * free IPv4. The account already has its primary address.
 *
 * @param  array<string, mixed>  $state
 */
function fakePanelicaIpv4Panel(array &$state): void
{
    $state = array_merge([
        'assigned' => ['ip-primary'],
        'available' => [
            ['id' => 'ip-v6', 'ip_address' => '2001:db8::10', 'ip_type' => 'ipv6'],
            ['id' => 'ip-taken', 'ip_address' => '198.51.100.9', 'ip_type' => 'ipv4', 'assigned_to_user_id' => 'acct-other'],
            ['id' => 'ip-new', 'ip_address' => '198.51.100.10', 'ip_type' => 'ipv4'],
        ],
        'patches' => [],
    ], $state);

    Http::fake(function (Request $request) use (&$state) {
        $url = $request->url();
        $method = $request->method();

        if ($method === 'GET' && str_ends_with($url, '/v1/ip-addresses/available')) {
            return Http::response(['data' => $state['available']], 200);
        }

        if ($method === 'GET' && preg_match('#/v1/ip-addresses/([^/]+)$#', $url, $matches)) {
            if (! empty($state['omit_ip_lookup_once'])) {
                $state['omit_ip_lookup_once'] = false;

                return Http::response(['data' => []], 200);
            }

            $id = rawurldecode($matches[1]);
            $row = collect($state['available'])->firstWhere('id', $id) ?? [
                'id' => $id,
                'ip_address' => $id === 'ip-primary' ? '198.51.100.1' : '198.51.100.10',
                'ip_type' => 'ipv4',
            ];
            $row['is_primary'] = $id === 'ip-primary';
            $row['assigned_to_user_id'] = in_array($id, $state['assigned'], true) ? 'acct-1' : null;

            return Http::response(['data' => $row], 200);
        }

        if ($method === 'GET' && str_ends_with($url, '/v1/accounts/acct-1')) {
            if (! empty($state['omit_account_ip_list_once'])) {
                $state['omit_account_ip_list_once'] = false;

                return Http::response(['data' => ['id' => 'acct-1']], 200);
            }

            return Http::response(['data' => [
                'id' => 'acct-1',
                'ip_addresses' => array_map(fn (string $id) => ['id' => $id], $state['assigned']),
            ]], 200);
        }

        if ($method === 'PATCH' && str_ends_with($url, '/v1/accounts/acct-1')) {
            $ids = $request->data()['ip_address_ids'] ?? [];
            $state['assigned'] = array_values($ids);
            $state['patches'][] = $ids;

            if (! empty($state['ambiguous_patch_once'])) {
                $state['ambiguous_patch_once'] = false;

                return Http::response(['message' => 'gateway timeout'], 504);
            }

            return Http::response(['data' => ['id' => 'acct-1']], 200);
        }

        return Http::response(['message' => 'Unexpected request: '.$method.' '.$url], 404);
    });
}

it('adds one free IPv4 address to the Panelica account', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $result = (new PanelicaModule)->applyAddon($service, panelicaIpv4Instruction());

    expect($result['success'])->toBeTrue()
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new'])
        ->and($state['patches'])->toBe([['ip-primary', 'ip-new']])
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['ip_id'])->toBe('ip-new')
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['status'])->toBe('applied');
});

it('does not allocate a second address when the same execution is applied again', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $module = new PanelicaModule;

    expect($module->applyAddon($service, panelicaIpv4Instruction())['success'])->toBeTrue();

    $patches = count($state['patches']);
    $result = $module->applyAddon($service->fresh(), panelicaIpv4Instruction());

    expect($result['success'])->toBeTrue()
        ->and($result['data']['idempotent'])->toBeTrue()
        ->and(count($state['patches']))->toBe($patches)
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new']);
});

it('refuses cleanly when the panel has no free IPv4 address', function () {
    $state = ['available' => [
        ['id' => 'ip-v6', 'ip_address' => '2001:db8::10', 'ip_type' => 'ipv6'],
    ]];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $result = (new PanelicaModule)->applyAddon($service, panelicaIpv4Instruction());

    expect($result['success'])->toBeFalse()
        ->and($result['data']['retryable'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($service->fresh()->module_data)->not->toHaveKey('dedicated_ipv4');
});

it('releases only the address recorded for the applied add-on', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $module = new PanelicaModule;

    expect($module->applyAddon($service, panelicaIpv4Instruction())['success'])->toBeTrue();

    $result = $module->removeAddon($service->fresh(), panelicaIpv4Instruction(2, 10, 1));

    expect($result['success'])->toBeTrue()
        ->and($state['assigned'])->toBe(['ip-primary'])
        ->and($state['patches'])->toHaveCount(2)
        ->and($state['patches'][1])->toBe(['ip-primary'])
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['status'])->toBe('removed');
});

it('keeps one address when PATCH applied but the response was ambiguous', function () {
    $state = ['ambiguous_patch_once' => true];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $module = new PanelicaModule;

    $first = $module->applyAddon($service, panelicaIpv4Instruction());
    expect($first['success'])->toBeFalse()
        ->and($first['data']['retryable'])->toBeTrue()
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new'])
        ->and($state['patches'])->toHaveCount(1)
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['status'])->toBe('reserved');

    $second = $module->applyAddon($service->fresh(), panelicaIpv4Instruction());
    expect($second['success'])->toBeTrue()
        ->and($second['data']['idempotent'])->toBeTrue()
        ->and($state['patches'])->toHaveCount(1)
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new'])
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['status'])->toBe('applied');
});

it('does not give a reserved address to another add-on on the same service', function () {
    $state = ['available' => [
        ['id' => 'ip-new', 'ip_address' => '198.51.100.10', 'ip_type' => 'ipv4'],
        ['id' => 'ip-alt', 'ip_address' => '198.51.100.11', 'ip_type' => 'ipv4'],
    ]];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $service->forceFill(['module_data' => [
        'panelica_user_id' => 'acct-1',
        'dedicated_ipv4' => ['executions' => [
            '99' => [
                'execution_id' => 99,
                'service_addon_id' => 99,
                'ip_id' => 'ip-new',
                'ip_address' => '198.51.100.10',
                'status' => 'reserved',
            ],
        ]],
    ]])->save();

    $result = (new PanelicaModule)->applyAddon($service, panelicaIpv4Instruction());

    expect($result['success'])->toBeTrue()
        ->and($state['patches'])->toBe([['ip-primary', 'ip-alt']])
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['ip_id'])->toBe('ip-alt')
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['99']['status'])->toBe('reserved');
});

it('does not give a reserved address to another add-on on the same server', function () {
    $state = ['available' => [
        ['id' => 'ip-new', 'ip_address' => '198.51.100.10', 'ip_type' => 'ipv4'],
        ['id' => 'ip-alt', 'ip_address' => '198.51.100.11', 'ip_type' => 'ipv4'],
    ]];
    fakePanelicaIpv4Panel($state);

    $server = panelicaIpv4Server();
    $service = panelicaIpv4Service($server);
    $other = panelicaIpv4Service($server);
    $other->forceFill(['module_data' => [
        'panelica_user_id' => 'acct-2',
        'dedicated_ipv4' => ['executions' => [
            '99' => [
                'execution_id' => 99,
                'service_addon_id' => 99,
                'ip_id' => 'ip-new',
                'ip_address' => '198.51.100.10',
                'status' => 'reserved',
            ],
        ]],
    ]])->save();

    $result = (new PanelicaModule)->applyAddon($service, panelicaIpv4Instruction());

    expect($result['success'])->toBeTrue()
        ->and($state['patches'])->toBe([['ip-primary', 'ip-alt']])
        ->and($service->fresh()->module_data['dedicated_ipv4']['executions']['1']['ip_id'])->toBe('ip-alt');
});

it('does not release an address when no assignment is recorded', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $result = (new PanelicaModule)->removeAddon($service, panelicaIpv4Instruction(2, 10, 1));

    expect($result['success'])->toBeFalse()
        ->and($result['data']['manual_required'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($state['assigned'])->toBe(['ip-primary']);
});

it('does not patch the account when its IP list is missing', function () {
    $state = ['omit_account_ip_list_once' => true];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $result = (new PanelicaModule)->applyAddon($service, panelicaIpv4Instruction());

    expect($result['success'])->toBeFalse()
        ->and($result['data']['retryable'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($state['assigned'])->toBe(['ip-primary'])
        ->and($service->fresh()->module_data)->not->toHaveKey('dedicated_ipv4');
});

it('does not release an address when the IP lookup is unusable', function () {
    $state = ['omit_ip_lookup_once' => true];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $service->forceFill(['module_data' => [
        'panelica_user_id' => 'acct-1',
        'dedicated_ipv4' => ['executions' => [
            '1' => [
                'execution_id' => 1,
                'service_addon_id' => 10,
                'ip_id' => 'ip-new',
                'ip_address' => '198.51.100.10',
                'status' => 'applied',
            ],
        ]],
    ]])->save();
    $state['assigned'] = ['ip-primary', 'ip-new'];

    $result = (new PanelicaModule)->removeAddon($service, panelicaIpv4Instruction(2, 10, 1));

    expect($result['success'])->toBeFalse()
        ->and($result['data']['retryable'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new']);
});

it('refuses to release an address another add-on still claims', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $service->forceFill(['module_data' => [
        'panelica_user_id' => 'acct-1',
        'dedicated_ipv4' => ['executions' => [
            '1' => [
                'execution_id' => 1,
                'service_addon_id' => 10,
                'ip_id' => 'ip-new',
                'ip_address' => '198.51.100.10',
                'status' => 'applied',
            ],
            '99' => [
                'execution_id' => 99,
                'service_addon_id' => 99,
                'ip_id' => 'ip-new',
                'ip_address' => '198.51.100.10',
                'status' => 'reserved',
            ],
        ]],
    ]])->save();
    $state['assigned'] = ['ip-primary', 'ip-new'];

    $result = (new PanelicaModule)->removeAddon($service, panelicaIpv4Instruction(2, 10, 1));

    expect($result['success'])->toBeFalse()
        ->and($result['data']['manual_required'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new']);
});

it('refuses to release a recorded address that became primary', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $service->forceFill([
        'module_data' => [
            'panelica_user_id' => 'acct-1',
            'dedicated_ipv4' => ['executions' => [
                '1' => [
                    'execution_id' => 1,
                    'service_addon_id' => 10,
                    'ip_id' => 'ip-primary',
                    'ip_address' => '198.51.100.1',
                    'status' => 'applied',
                ],
            ]],
        ],
    ])->save();

    $result = (new PanelicaModule)->removeAddon($service, panelicaIpv4Instruction(2, 10, 1));

    expect($result['success'])->toBeFalse()
        ->and($result['data']['manual_required'])->toBeTrue()
        ->and($state['patches'])->toBe([])
        ->and($state['assigned'])->toBe(['ip-primary']);
});

it('completes apply and removal through the add-on executor', function () {
    $state = [];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());

    $definition = ProductAddon::create([
        'name' => 'Dedicated IPv4',
        'hidden' => false,
        'retired' => false,
        'tax' => false,
        'fulfillment_module' => 'panelica',
        'operation' => 'increment',
        'parameter' => 'dedicated_ipv4',
        'value' => '1',
        'unit' => null,
        'options' => [],
        'auto_fulfill' => true,
    ]);

    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id,
        'addon_id' => $definition->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => 'active',
        'fulfillment_config' => $definition->fulfillmentConfig(),
        'fulfillment_status' => AddonExecutionStatus::NotConfigured,
    ]);

    $executor = app(AddonExecutionService::class);

    $apply = $executor->enqueueApply($serviceAddon);
    expect($apply)->not->toBeNull()
        ->and($executor->execute($apply))->toBeTrue()
        ->and($apply->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($serviceAddon->fresh()->status)->toBe('active')
        ->and($serviceAddon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::Completed)
        ->and($state['assigned'])->toBe(['ip-primary', 'ip-new']);

    $remove = $executor->enqueueRemoval($serviceAddon->fresh());
    expect($remove)->not->toBeNull()
        ->and($executor->execute($remove))->toBeTrue()
        ->and($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($serviceAddon->fresh()->status)->toBe('active')
        ->and($serviceAddon->fresh()->fulfillment_status)->toBe(AddonExecutionStatus::Cancelled)
        ->and($state['assigned'])->toBe(['ip-primary']);
});

// An apply that never picked an address (the panel had none free) leaves
// nothing to take back. Cancelling the add-on used to end in manual review
// ("No dedicated IPv4 assignment is recorded") all the same.
it('closes the removal of an add-on whose apply never reserved an address', function () {
    $state = ['available' => [
        ['id' => 'ip-v6', 'ip_address' => '2001:db8::10', 'ip_type' => 'ipv6'],
    ]];
    fakePanelicaIpv4Panel($state);

    $service = panelicaIpv4Service(panelicaIpv4Server());
    $definition = ProductAddon::create([
        'name' => 'Dedicated IPv4', 'hidden' => false, 'retired' => false, 'tax' => false,
        'fulfillment_module' => 'panelica', 'operation' => 'increment', 'parameter' => 'dedicated_ipv4',
        'value' => '1', 'unit' => null, 'options' => [], 'auto_fulfill' => true,
    ]);
    $serviceAddon = ServiceAddon::create([
        'service_id' => $service->id, 'addon_id' => $definition->id, 'client_id' => $service->client_id,
        'qty' => 1, 'amount' => 10, 'billing_cycle' => 'Monthly', 'status' => 'active',
        'fulfillment_config' => $definition->fulfillmentConfig(), 'fulfillment_status' => AddonExecutionStatus::NotConfigured,
    ]);

    $executor = app(AddonExecutionService::class);
    $apply = $executor->enqueueApply($serviceAddon);
    $executor->execute($apply);
    expect($apply->fresh()->status)->not->toBe(AddonExecutionStatus::Completed)
        ->and($apply->fresh()->attempts)->toBeGreaterThan(0);

    app(\App\Services\AddonService::class)->cancel($serviceAddon->fresh());

    $remove = \App\Models\ServiceAddonExecution::where('service_addon_id', $serviceAddon->id)->where('action', 'remove')->latest('id')->first();
    expect($remove)->not->toBeNull()
        ->and($executor->execute($remove))->toBeTrue()
        ->and($remove->fresh()->status)->toBe(AddonExecutionStatus::Completed)
        ->and($state['patches'])->toBe([]);
});
