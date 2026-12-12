<?php

declare(strict_types=1);

namespace App\Services\Module;

use App\Contracts\ModuleManifestInterface;
use App\Contracts\ModuleOptionSourceInterface;
use App\Contracts\ModuleServerFormInterface;
use App\Contracts\ModuleUsageInterface;
use App\Contracts\UsageProvider;
use App\Support\Module\LegacyUsageProvider;
use App\Support\Module\ModuleManifest;
use App\Support\Module\ServerFormProfile;
use Throwable;
use WeakMap;

/**
 * Builds one ModuleManifest for a module, whichever contracts it implements.
 *
 * The manifest wins member by member; a legacy interface fills what the
 * manifest does not declare. Every call is guarded: a declaration that throws
 * or returns the wrong shape counts as "not declared" here and is reported by
 * module:check, never as a broken form.
 */
final class ModuleManifestResolver
{
    /** @var WeakMap<object, ModuleManifest> */
    private WeakMap $cache;

    public function __construct()
    {
        $this->cache = new WeakMap;
    }

    public function for(object $module): ModuleManifest
    {
        if (isset($this->cache[$module])) {
            return $this->cache[$module];
        }

        $declared = $this->declared($module);
        $legacy = $this->legacy($module);

        $manifest = new ModuleManifest(
            serverForm: $declared->serverForm ?? $legacy->serverForm,
            optionSources: $declared->optionSources !== [] ? $declared->optionSources : $legacy->optionSources,
            usage: $declared->usage ?? $legacy->usage,
            settingsSchema: $declared->settingsSchema,
            clientPanelPort: $this->validPort($declared->clientPanelPort),
        );

        return $this->cache[$module] = $manifest;
    }

    /**
     * A port a link can be built from, or null. A number outside the range is
     * "not declared", so the caller keeps the server's own port.
     */
    private function validPort(?int $port): ?int
    {
        return $port !== null && $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * What the module says itself. A malformed or throwing manifest is treated
     * as absent; the legacy contracts then answer.
     */
    private function declared(object $module): ModuleManifest
    {
        if (! $module instanceof ModuleManifestInterface) {
            return new ModuleManifest;
        }

        try {
            $manifest = $module->manifest();
        } catch (Throwable) {
            return new ModuleManifest;
        }

        return $manifest instanceof ModuleManifest ? $manifest : new ModuleManifest;
    }

    private function legacy(object $module): ModuleManifest
    {
        return new ModuleManifest(
            serverForm: $this->legacyServerForm($module),
            optionSources: $this->legacyOptionSources($module),
            usage: $this->legacyUsage($module),
        );
    }

    private function legacyServerForm(object $module): ?ServerFormProfile
    {
        if (! $module instanceof ModuleServerFormInterface) {
            return null;
        }

        try {
            $profile = $module->serverFormProfile();
        } catch (Throwable) {
            return null;
        }

        if (! is_array($profile)) {
            return null;
        }

        $typed = ServerFormProfile::fromArray($profile);

        return $typed->toArray() === [] ? null : $typed;
    }

    /**
     * @return list<string>
     */
    private function legacyOptionSources(object $module): array
    {
        if (! $module instanceof ModuleOptionSourceInterface) {
            return [];
        }

        try {
            $sources = $module->optionSources();
        } catch (Throwable) {
            return [];
        }

        if (! is_array($sources)) {
            return [];
        }

        $clean = [];
        foreach ($sources as $source) {
            if (! is_string($source)) {
                continue;
            }
            $source = trim($source);
            if ($source !== '' && ! in_array($source, $clean, true)) {
                $clean[] = $source;
            }
        }

        return $clean;
    }

    private function legacyUsage(object $module): ?UsageProvider
    {
        if ($module instanceof ModuleUsageInterface) {
            return new LegacyUsageProvider($module);
        }

        return $module instanceof UsageProvider ? $module : null;
    }
}
