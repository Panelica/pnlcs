<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Service;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Optional customer-area slot for a server module.
 *
 * A module that implements this interface draws its own section on the
 * customer's service page; a module without it keeps the historical
 * clientAreaPanel() method detection.
 */
interface ModuleClientAreaInterface
{
    public function clientAreaPanel(Service $service): ?Htmlable;
}
