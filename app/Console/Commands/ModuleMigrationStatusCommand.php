<?php

namespace App\Console\Commands;

use App\Contracts\ModuleConfigProviderInterface;
use App\Services\Module\ModuleRegistry;
use App\Support\Module\ConfigScope;
use Illuminate\Console\Command;

class ModuleMigrationStatusCommand extends Command
{
    protected $signature = 'module:migration-status {--type= : Limit the report to one module type}';

    protected $description = 'Show which modules use the platform configuration contracts';

    public function handle(ModuleRegistry $registry): int
    {
        $only = strtolower(trim((string) $this->option('type')));
        $scopes = [
            'server' => [ConfigScope::Server, ConfigScope::Product],
            'gateway' => [ConfigScope::Gateway],
            'registrar' => [ConfigScope::Registrar],
            'ssl' => [ConfigScope::Ssl],
        ];

        $rows = [];
        foreach ($scopes as $type => $typeScopes) {
            if ($only !== '' && $only !== $type) {
                continue;
            }

            foreach ($registry->classesOf($type) as $name => $class) {
                try {
                    $module = app($class);
                } catch (\Throwable) {
                    $rows[] = [$type, $name, 'error', 'error', '—'];

                    continue;
                }

                $platform = $module instanceof ModuleConfigProviderInterface;
                $counts = [];
                foreach ($typeScopes as $scope) {
                    $counts[] = $platform ? (string) count($registry->configFields($type, $name, $scope)) : '—';
                }

                $rows[] = [
                    $type,
                    $name,
                    $registry->isDiscovered($type, $name) ? 'manifest' : 'core',
                    $platform ? 'platform' : 'legacy',
                    implode(' / ', $counts),
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $this->table(
            ['Type', 'Module', 'Source', 'Config', 'Fields (own scope)'],
            $rows,
        );

        $platform = count(array_filter($rows, static fn (array $row): bool => $row[3] === 'platform'));
        $this->info(sprintf(
            '%d module(s): %d on the platform contracts, %d on the legacy path.',
            count($rows),
            $platform,
            count($rows) - $platform,
        ));

        return self::SUCCESS;
    }
}
