<?php

use App\Services\Module\ModuleRegistry;
use Tests\Support\BrokenCredentialDeclarationModule;

/*
 * A module whose credential declaration throws used to be cached as
 * ModuleCredential::none(), a non-empty array. Callers read a non-empty
 * descriptor as "the module declares its credentials" and skipped the legacy
 * credential check, so the server was saved with none at all.
 */

it('treats a credential declaration that throws as no declaration, so the legacy checks still apply', function () {
    $registry = app(ModuleRegistry::class);
    $registry->registerServer('brokencred', BrokenCredentialDeclarationModule::class);

    expect($registry->credentialDescriptor('server', 'brokencred'))->toBe([])
        // and again, from the cache
        ->and($registry->credentialDescriptor('server', 'brokencred'))->toBe([]);
});
