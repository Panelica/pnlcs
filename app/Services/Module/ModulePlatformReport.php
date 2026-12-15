<?php

declare(strict_types=1);

namespace App\Services\Module;

use App\Contracts\ModuleCapabilitiesInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleProductPanelInterface;
use App\Support\Module\ConfigScope;

/**
 * One description of how every installed module is configured.
 *
 * `module:migration-status` prints it and the admin module platform page
 * renders it, so both always tell the same story.
 */
final class ModulePlatformReport
{
    /**
     * The scopes each module type answers for, and the order the report lists
     * the types in.
     *
     * @var array<string, list<ConfigScope>>
     */
    private const SCOPES = [
        'server' => [ConfigScope::Server, ConfigScope::Product],
        'gateway' => [ConfigScope::Gateway],
        'registrar' => [ConfigScope::Registrar],
        'ssl' => [ConfigScope::Ssl],
    ];

    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleManifestResolver $manifests,
    ) {}

    /**
     * @return list<array{
     *     type: string,
     *     name: string,
     *     source: string,
     *     platform: bool,
     *     fields: array<string, int>,
     *     capabilities: list<string>,
     *     declares: list<string>,
     *     product_card: bool,
     *     error: bool
     * }>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (self::SCOPES as $type => $scopes) {
            foreach ($this->registry->classesOf($type) as $name => $class) {
                $name = (string) $name;

                try {
                    $module = app($class);
                } catch (\Throwable) {
                    $rows[] = [
                        'type' => $type,
                        'name' => $name,
                        'source' => $this->registry->isDiscovered($type, $name) ? 'manifest' : 'core',
                        'platform' => false,
                        'fields' => [],
                        'capabilities' => [],
                        'declares' => [],
                        'product_card' => false,
                        'error' => true,
                    ];

                    continue;
                }

                $platform = $module instanceof ModuleConfigProviderInterface;
                $fields = [];
                foreach ($scopes as $scope) {
                    $fields[$scope->value] = $platform
                        ? count($this->registry->configFields($type, $name, $scope))
                        : 0;
                }

                $capabilities = [];
                if ($module instanceof ModuleCapabilitiesInterface) {
                    try {
                        $capabilities = $module->capabilities();
                    } catch (\Throwable) {
                        $capabilities = [];
                    }
                }

                $rows[] = [
                    'type' => $type,
                    'name' => $name,
                    'source' => $this->registry->isDiscovered($type, $name) ? 'manifest' : 'core',
                    'platform' => $platform,
                    'fields' => $fields,
                    'capabilities' => $capabilities,
                    'declares' => $this->declares($module),
                    'product_card' => $module instanceof ModuleProductPanelInterface,
                    'error' => false,
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['type'], $a['name']] <=> [$b['type'], $b['name']]);

        return $rows;
    }

    /**
     * What the module declares in its manifest (or through the contracts the
     * manifest replaced): its server form, its option lists, its usage
     * metrics, a settings schema. A module can be on the legacy path for its
     * configuration and still declare these, and the report said nothing of
     * it: cPanel, Plesk, DirectAdmin, aaPanel and Vultr read as plain legacy.
     *
     * @return list<string>
     */
    private function declares(object $module): array
    {
        try {
            $manifest = $this->manifests->for($module);
        } catch (\Throwable) {
            return [];
        }

        return array_keys(array_filter([
            'form' => $manifest->serverForm !== null,
            'options' => $manifest->optionSources !== [],
            'usage' => $manifest->usage !== null,
            'settings' => $manifest->settingsSchema !== null,
        ]));
    }

    /**
     * The rows grouped by module type, in the order the report lists them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function grouped(): array
    {
        $grouped = [];
        foreach ($this->rows() as $row) {
            $grouped[$row['type']][] = $row;
        }

        return $grouped;
    }
}
