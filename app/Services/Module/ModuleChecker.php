<?php

declare(strict_types=1);

namespace App\Services\Module;

use App\Contracts\ModuleCapabilitiesInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleManifestInterface;
use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use App\Support\Module\ModuleCredential;
use App\Support\Module\ModuleManifest;
use App\Support\Module\ModulePlatform;
use Illuminate\Support\ServiceProvider;
use ReflectionMethod;
use Throwable;

/**
 * Validates installed modules against the platform contracts.
 *
 * `php artisan module:check` prints this report. The check is read-only: it
 * never loads a module's provider or runs its code beyond constructing the
 * module and asking it for declarations.
 */
final class ModuleChecker
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleConfigSchema $schema,
    ) {}

    /**
     * @return array{checked: int, issues: array<string, list<string>>}
     */
    public function checkAll(): array
    {
        $checked = 0;
        $issues = [];

        foreach (glob(base_path('modules/*/*/pnlcs.json')) ?: [] as $manifestPath) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            if (! is_array($manifest)) {
                $issues[$manifestPath][] = 'manifest is not valid JSON';

                continue;
            }

            // A manifest without a class belongs to a module the core itself
            // registers; the contract check below covers it.
            if (trim((string) ($manifest['class'] ?? '')) === '') {
                continue;
            }

            $type = strtolower(trim((string) ($manifest['type'] ?? '')));
            $name = strtolower(trim((string) ($manifest['name'] ?? '')));
            $class = trim((string) $manifest['class']);
            $checked++;

            foreach ($this->checkClass($type, $name, $class, $manifest) as $issue) {
                $issues["{$type}/{$name}"][] = $issue;
            }
        }

        foreach (ModuleRegistry::TYPE_CONTRACTS as $type => $interface) {
            foreach ($this->registry->classesOf($type) as $name => $class) {
                $checked++;

                foreach ($this->checkClass($type, (string) $name, (string) $class, []) as $issue) {
                    $issues["{$type}/{$name}"][] = $issue;
                }
            }
        }

        return ['checked' => $checked, 'issues' => $issues];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    public function checkClass(string $type, string $name, string $class, array $manifest = []): array
    {
        $issues = [];

        if ($name === '') {
            $issues[] = 'manifest has no name';
        }
        if (! isset(ModuleRegistry::TYPE_CONTRACTS[$type])) {
            $issues[] = "unknown module type [{$type}]";

            return $issues;
        }
        if (! class_exists($class)) {
            $issues[] = "class [{$class}] does not exist";

            return $issues;
        }

        $interface = ModuleRegistry::TYPE_CONTRACTS[$type];
        if (! is_subclass_of($class, $interface)) {
            $issues[] = "class [{$class}] does not implement {$interface}";
        }

        $provider = trim((string) ($manifest['provider'] ?? ''));
        if ($provider !== '') {
            if (! class_exists($provider)) {
                $issues[] = "provider [{$provider}] does not exist";
            } elseif (! is_subclass_of($provider, ServiceProvider::class)) {
                $issues[] = "provider [{$provider}] is not a service provider";
            }
        }

        $version = trim((string) ($manifest['version'] ?? ''));
        if ($version !== '' && preg_match('/^\d+\.\d+(\.\d+)?([.-][A-Za-z0-9.-]+)?$/', $version) !== 1) {
            $issues[] = "version [{$version}] is not valid";
        }

        $requires = $manifest['requires'] ?? [];
        if (is_array($requires)) {
            foreach ((array) ($requires['contracts'] ?? []) as $contract) {
                if (! in_array((string) $contract, ModulePlatform::CONTRACTS, true)) {
                    $issues[] = "requires unsupported contract [{$contract}]";
                }
            }
        } elseif ($requires !== null) {
            $issues[] = 'requires must be an object';
        }

        try {
            $module = app($class);
        } catch (Throwable $exception) {
            $issues[] = 'cannot be constructed: '.$exception::class;

            return $issues;
        }

        if ($module instanceof ModuleConfigProviderInterface) {
            foreach (ConfigScope::cases() as $scope) {
                try {
                    $this->schema->normalize($module->configSchema($scope->value), $scope);
                } catch (Throwable $exception) {
                    $issues[] = "configSchema({$scope->value}): ".$exception->getMessage();
                }
            }

            try {
                ModuleCredential::normalize($module->credentialRequirement());
            } catch (Throwable $exception) {
                $issues[] = 'credentialRequirement: '.$exception->getMessage();
            }
        }

        if ($module instanceof ModuleCapabilitiesInterface) {
            try {
                $module->capabilities();
            } catch (Throwable $exception) {
                $issues[] = 'capabilities: '.$exception::class;
            }
        }

        if ($module instanceof ModuleManifestInterface) {
            try {
                $declared = $module->manifest();
            } catch (Throwable $exception) {
                $issues[] = 'manifest(): '.$exception::class;
                $declared = null;
            }

            if ($declared !== null && ! $declared instanceof ModuleManifest) {
                $issues[] = 'manifest() must return '.ModuleManifest::class;
            } elseif ($declared instanceof ModuleManifest) {
                foreach ($declared->optionSources as $source) {
                    if (! is_string($source) || trim($source) === '') {
                        $issues[] = 'manifest option source is not a method name';

                        continue;
                    }
                    if (! method_exists($module, $source)) {
                        $issues[] = "manifest option source [{$source}] does not exist";

                        continue;
                    }
                    try {
                        $method = new ReflectionMethod($module, $source);
                    } catch (\ReflectionException) {
                        $issues[] = "manifest option source [{$source}] is not readable";

                        continue;
                    }
                    if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                        $issues[] = "manifest option source [{$source}] has an unsafe shape";
                    }
                }
            }
        }

        return $issues;
    }
}
