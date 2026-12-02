<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Optional capability declaration for any module type.
 *
 * A capability is something the platform or the screens may offer because the
 * module says it can do it: usage polling, add-ons, backups, single sign-on,
 * an admin panel, service-page fields. A module without this interface keeps
 * the old method_exists detection.
 */
interface ModuleCapabilitiesInterface
{
    /** @return list<string> */
    public function capabilities(): array;
}
