<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Module\ModuleManifest;

/**
 * One aggregate entry point for everything a module declares.
 *
 * The manifest composes typed values instead of adding another interface per
 * capability. A module may answer for some capabilities on the manifest and
 * keep the legacy interfaces for the rest; the resolver adapts whichever is
 * present (see docs/developer/adr/0001-module-manifest.md).
 */
interface ModuleManifestInterface
{
    public function manifest(): ModuleManifest;
}
