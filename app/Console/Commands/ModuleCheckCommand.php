<?php

namespace App\Console\Commands;

use App\Services\Module\ModuleChecker;
use Illuminate\Console\Command;

class ModuleCheckCommand extends Command
{
    protected $signature = 'module:check
        {--type= : Limit the check to one module type}
        {--name= : Limit the check to one module name}';

    protected $description = 'Validate installed module manifests and platform contracts';

    public function handle(ModuleChecker $checker): int
    {
        $type = strtolower(trim((string) $this->option('type')));
        $name = strtolower(trim((string) $this->option('name')));

        $report = $checker->checkAll();
        $issues = $report['issues'];

        if ($type !== '' || $name !== '') {
            $issues = array_filter(
                $issues,
                static function (string $key) use ($type, $name): bool {
                    [$keyType, $keyName] = array_pad(explode('/', $key, 2), 2, '');

                    return ($type === '' || $keyType === $type)
                        && ($name === '' || $keyName === $name);
                },
                ARRAY_FILTER_USE_KEY,
            );
        }

        $rows = [];
        foreach ($issues as $key => $list) {
            foreach ($list as $issue) {
                $rows[] = [$key, $issue];
            }
        }

        if ($rows !== []) {
            $this->table(['Module', 'Issue'], $rows);
            $this->error(sprintf(
                '%d issue(s) in %d checked module(s).',
                count($rows),
                $report['checked'],
            ));

            return self::FAILURE;
        }

        $this->info(sprintf('All %d module(s) pass the platform check.', $report['checked']));

        return self::SUCCESS;
    }
}
