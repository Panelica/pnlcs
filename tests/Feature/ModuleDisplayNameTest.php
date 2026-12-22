<?php

use App\Providers\ModuleServiceProvider;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Facades\File;

/*
 * A module found through its pnlcs.json is labelled on the forms with the
 * "display_name" its manifest gives. Its getModuleName() has to be its key,
 * because AbstractServerModule finds servers with Server::where('type',
 * getModuleName()), so without this a module named "vpnresellers" could only
 * be shown as "Vpnresellers".
 */

const ZZ_DISPLAY_NAME_DIRS = ['ZzNamedServer', 'ZzUnnamedServer'];

function writeServerModule(string $folder, string $key, array $manifest): void
{
    $dir = base_path("modules/Servers/{$folder}");
    File::ensureDirectoryExists($dir);
    $namespace = "Modules\\Servers\\{$folder}";
    File::put("{$dir}/{$folder}Module.php", "<?php\n\nnamespace {$namespace};\n\n"
        ."class {$folder}Module extends \\Modules\\Servers\\Custom\\CustomModule\n{\n"
        ."    public function getModuleName(): string\n    {\n        return '{$key}';\n    }\n}\n");
    File::put("{$dir}/pnlcs.json", json_encode($manifest + ['name' => $key, 'type' => 'server', 'class' => "{$namespace}\\{$folder}Module"]));
}

function displayNameRegistry(): ModuleRegistry
{
    app()->forgetInstance(ModuleRegistry::class);
    (new ModuleServiceProvider(app()))->register();

    return app(ModuleRegistry::class);
}

beforeEach(function () {
    foreach (ZZ_DISPLAY_NAME_DIRS as $folder) {
        File::deleteDirectory(base_path("modules/Servers/{$folder}"));
    }
});

afterEach(function () {
    foreach (ZZ_DISPLAY_NAME_DIRS as $folder) {
        File::deleteDirectory(base_path("modules/Servers/{$folder}"));
    }
    displayNameRegistry();
});

test('a discovered module is labelled with the display name its manifest gives', function () {
    writeServerModule('ZzNamedServer', 'zznamedserver', ['display_name' => 'Zz Named Server']);

    $names = displayNameRegistry()->serverModuleNames(true);

    expect($names['zznamedserver'] ?? null)->toBe('Zz Named Server');
});

test('without a display name the label is what it was', function () {
    writeServerModule('ZzUnnamedServer', 'zzunnamedserver', []);

    expect(displayNameRegistry()->serverModuleNames(true)['zzunnamedserver'] ?? null)->toBe('Zzunnamedserver');
});

test('the built-in labels are unchanged', function () {
    $names = displayNameRegistry()->serverModuleNames(true);

    expect($names['cpanel'])->toBe('cPanel/WHM')
        ->and($names['proxmox'])->toBe('Proxmox VE')
        ->and($names['panelica'])->toBe('Panelica');
});
