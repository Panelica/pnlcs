<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Server;
use App\Services\Module\ModuleConfigService;
use App\Support\ServerAddress;
use Illuminate\Support\Facades\Http;
use Modules\Servers\AaPanel\AaPanelModule;
use Modules\Servers\CPanel\CPanelModule;
use Modules\Servers\DirectAdmin\DirectAdminModule;
use Modules\Servers\HestiaCP\HestiaCPModule;
use Modules\Servers\Plesk\PleskModule;

/*
 * A cPanel, Plesk, DirectAdmin, HestiaCP or aaPanel server's TLS certificate
 * can be checked.
 *
 * Every call to these panels skipped certificate checking, with no way to
 * turn it on, so whoever sat between the billing panel and the server could
 * read and change what passed (API tokens, admin passwords, the passwords of
 * new accounts). Proxmox and Panelica servers have a "check the certificate"
 * box; these five now have the same one. It is off unless ticked, so a panel
 * reached by IP or with its own certificate keeps working.
 */
dataset('panels', [
    'cPanel' => ['cpanel', CPanelModule::class, 2087],
    'Plesk' => ['plesk', PleskModule::class, 8443],
    'DirectAdmin' => ['directadmin', DirectAdminModule::class, 2222],
    'HestiaCP' => ['hestiacp', HestiaCPModule::class, 8083],
    'aaPanel' => ['aapanel', AaPanelModule::class, 39361],
]);

/** @return ArrayObject<int, array<string, mixed>> the options of every call made */
function panelCallOptions(): ArrayObject
{
    $seen = new ArrayObject;
    Http::fake(function ($request, array $options) use ($seen) {
        $seen->append($options);

        return Http::response('{}', 200);
    });

    return $seen;
}

function panelServer(string $type, int $port, array $settings = []): Server
{
    ServerAddress::resolveUsing(fn (): array => ['203.0.113.10']);

    return Server::factory()->create([
        'type' => $type, 'hostname' => 'panel.example.test', 'ip_address' => '203.0.113.10', 'port' => $port,
        'username' => 'admin', 'password' => 'secret', 'access_hash' => 'key:secret',
        'settings' => $settings ?: null,
    ]);
}

afterEach(fn () => ServerAddress::resolveUsing(null));

test('a ticked server has its certificate checked on every call', function (string $type, string $class, int $port) {
    $seen = panelCallOptions();

    app($class)->testConnection(panelServer($type, $port, ['verify_tls' => true]));

    expect($seen->count())->toBeGreaterThan(0);
    foreach ($seen as $options) {
        expect($options['verify'] ?? null)->toBeTrue();
    }
})->with('panels');

test('it stays off unless ticked, as before', function (string $type, string $class, int $port) {
    $seen = panelCallOptions();

    app($class)->testConnection(panelServer($type, $port));

    expect($seen->count())->toBeGreaterThan(0);
    foreach ($seen as $options) {
        expect($options['verify'] ?? null)->toBeFalse();
    }
})->with('panels');

test('the server form offers the box, saves it and clears it', function (string $type, string $class, int $port) {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
    $fields = [
        'name' => 'Panel', 'hostname' => 'panel.example.test', 'ip_address' => '203.0.113.9',
        'port' => $port, 'type' => $type, 'username' => 'admin', 'password' => 'secret', 'access_hash' => 'key:secret',
        'max_accounts' => 100, 'active' => 1,
    ];

    expect(array_column(app(ModuleConfigService::class)->serverFields($type), 'name'))->toContain('verify_tls');

    $this->actingAs($admin, 'admin')->post(route('admin.config.servers.store'), $fields + ['settings' => ['verify_tls' => '1']])
        ->assertRedirect()->assertSessionHasNoErrors();
    $server = Server::where('hostname', 'panel.example.test')->firstOrFail();
    expect($server->setting('verify_tls'))->toBeTrue();

    $this->actingAs($admin, 'admin')->put(route('admin.config.servers.update', $server), array_merge($fields, ['password' => '', 'access_hash' => '']))
        ->assertRedirect()->assertSessionHasNoErrors();
    expect((bool) $server->fresh()->setting('verify_tls'))->toBeFalse()
        // Unticking the box is all the edit did: the credentials are kept.
        ->and($server->fresh()->username)->toBe('admin');
})->with('panels');

test('no call to these panels skips the check unconditionally', function () {
    foreach (['CPanel/CPanelModule.php', 'Plesk/PleskModule.php', 'DirectAdmin/DirectAdminModule.php', 'HestiaCP/HestiaCPModule.php', 'AaPanel/AaPanelClient.php'] as $file) {
        expect(file_get_contents(base_path('modules/Servers/'.$file)))->not->toContain('withoutVerifying()');
    }
});
