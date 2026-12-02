<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Service;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Optional admin-screen slots for a server module.
 *
 * A module that implements this interface gets a typed contract instead of the
 * historical method_exists conventions. A module that does not keeps the old
 * behaviour; the platform reads the same method names.
 */
interface ModuleAdminPanelInterface
{
    /** A section on the staff service page. */
    public function adminAreaPanel(Service $service): ?Htmlable;

    /**
     * Staff buttons: method name => translated label.
     *
     * @return array<string, string>
     */
    public function adminActions(?Service $service = null): array;

    /**
     * Extra fields for the staff service tab.
     *
     * @return array<string, mixed>
     */
    public function adminServiceFields(Service $service): array;

    /**
     * Persist the fields returned by adminServiceFields().
     *
     * @param  array<string, mixed>  $values
     */
    public function saveAdminServiceFields(Service $service, array $values): void;
}
