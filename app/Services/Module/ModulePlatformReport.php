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

    public function __construct(private readonly ModuleRegistry $registry) {}

    /**
     * @return list<array{
     *     type: string,
     *     name: string,
     *     source: string,
     *     platform: bool,
     *     fields: array<string, int>,
     *     capabilities: list<string>,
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
                    'product_card' => $module instanceof ModuleProductPanelInterface,
                    'error' => false,
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['type'], $a['name']] <=> [$b['type'], $b['name']]);

        return $rows;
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
