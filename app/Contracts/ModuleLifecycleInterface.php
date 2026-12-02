<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Optional install/upgrade/uninstall lifecycle for a module.
 *
 * A module without this interface is installed by copying its folder and
 * running migrations. A module that implements it can prepare or remove its
 * own data; the platform never deletes data behind an operator's back, so
 * uninstall() receives whether the operator asked to keep it.
 */
interface ModuleLifecycleInterface
{
    public function install(): void;

    public function upgrade(string $fromVersion): void;

    public function uninstall(bool $keepData): void;
}
