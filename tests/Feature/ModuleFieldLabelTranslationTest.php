<?php

use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;

/*
 * A module may name a field's label and description with a translation key
 * (docs/developer/modules-platform.md: 'acmecloud::fields.quota'). The form
 * printed the key itself. A plain label still prints as it is: __() returns
 * a string that is not a key unchanged.
 */
it('translates a module field label and description given as a key, and leaves plain text alone', function () {
    app()->setLocale('en');
    $fields = app(ModuleConfigSchema::class)->normalize([
        ['name' => 'quota', 'label' => 'admin.products.module_settings', 'description' => 'admin.servers.credentials', 'type' => 'text'],
        ['name' => 'plain', 'label' => 'Plain label', 'type' => 'text'],
    ], ConfigScope::Product);

    $html = view('admin.config.partials.module-fields', ['fields' => $fields, 'values' => [], 'prefix' => 'module_config'])->render();

    expect($html)->toContain(e(__('admin.products.module_settings')))
        ->and($html)->toContain(e(__('admin.servers.credentials')))
        ->and($html)->not->toContain('admin.products.module_settings')
        ->and($html)->toContain('Plain label');
});
