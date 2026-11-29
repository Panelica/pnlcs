<?php

namespace App\Contracts;

use App\Models\Service;
use App\Support\Addons\AddonInstruction;

/**
 * Optional capability for server modules that can apply purchased add-on
 * effects. ServerModuleInterface stays unchanged, so modules that do not
 * support add-ons keep working exactly as before.
 */
interface ServiceAddonModuleInterface
{
    /**
     * @return array{
     *     operations?: array<int, string>,
     *     parameters?: array<string, array{unit?: string|null, min?: int|float|null, max?: int|float|null}>
     * }
     */
    public function addonCapabilities(): array;

    /**
     * @return array{success: bool, message: string, data?: array<string, mixed>}
     */
    public function validateAddon(Service $service, AddonInstruction $instruction): array;

    /**
     * @return array{success: bool, message: string, data?: array<string, mixed>}
     */
    public function applyAddon(Service $service, AddonInstruction $instruction): array;

    /**
     * @return array{success: bool, message: string, data?: array<string, mixed>}
     */
    public function removeAddon(Service $service, AddonInstruction $instruction): array;

    /**
     * @return array{success: bool, message: string, data?: array<string, mixed>}
     */
    public function getAddonStatus(Service $service, AddonInstruction $instruction): array;
}
