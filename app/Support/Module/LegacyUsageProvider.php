<?php

declare(strict_types=1);

namespace App\Support\Module;

use App\Contracts\ModuleUsageInterface;
use App\Contracts\UsageProvider;
use App\Models\Service;

/**
 * Adapts a module that still implements ModuleUsageInterface.
 *
 * The legacy interface is a thin shim from 1.x; the platform reads usage
 * through UsageProvider so a manifest module and a legacy module are treated
 * the same way. Remove this class with the interface in 2.0.
 */
final class LegacyUsageProvider implements UsageProvider
{
    public function __construct(private readonly ModuleUsageInterface $module) {}

    public function metrics(): array
    {
        return $this->module->usageMetrics();
    }

    public function snapshot(Service $service): array
    {
        return $this->module->usageSnapshot($service);
    }
}
