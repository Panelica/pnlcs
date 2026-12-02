<?php

declare(strict_types=1);

namespace App\Support\Module;

/**
 * Platform constants shared by the registry, the checker and the docs.
 */
final class ModulePlatform
{
    /** The platform contract version this core implements. */
    public const VERSION = '1.0';

    /** Contract names a module may require in its manifest. */
    public const CONTRACTS = [
        'config@1',
        'panel@1',
        'retry@1',
        'lifecycle@1',
    ];

    /** Module types the platform knows about. */
    public const TYPES = [
        'server',
        'gateway',
        'registrar',
        'ssl',
        'addon',
        'widget',
        'report',
    ];
}
