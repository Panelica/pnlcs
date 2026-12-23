<?php

use App\Services\Module\ModuleUsage;

/*
 * A usage metric's label is translated only when the translation is text.
 * A label that names a whole lang file ("messages", or "Messages" on a
 * case-insensitive filesystem such as macOS) gets an array back from __(),
 * which the usage endpoint turned into a 500.
 */

function muLabel(string $label): string
{
    $method = new ReflectionMethod(ModuleUsage::class, 'label');

    return $method->invoke(app(ModuleUsage::class), $label);
}

it('keeps a label that names a whole lang file as it is', function () {
    expect(muLabel('messages'))->toBe('messages');
});

it('still translates a label that has a translation, and keeps one that has none', function () {
    expect(muLabel('common.status.active'))->toBe(__('common.status.active'))
        ->and(muLabel('Disk space used'))->toBe('Disk space used');
});
