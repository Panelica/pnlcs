<?php

namespace App\Console\Commands;

use App\Services\Module\ModulePlatformReport;
use Illuminate\Console\Command;

class ModuleMigrationStatusCommand extends Command
{
    protected $signature = 'module:migration-status {--type= : Limit the report to one module type}';

    protected $description = 'Show which modules use the platform configuration contracts';

    public function handle(ModulePlatformReport $report): int
    {
        $only = strtolower(trim((string) $this->option('type')));

        $rows = [];
        foreach ($report->rows() as $row) {
            if ($only !== '' && $only !== $row['type']) {
                continue;
            }

            if ($row['error']) {
                $rows[] = [$row['type'], $row['name'], 'error', 'error', '—', '—'];

                continue;
            }

            $counts = [];
            foreach ($row['fields'] as $count) {
                $counts[] = $row['platform'] ? (string) $count : '—';
            }

            $rows[] = [
                $row['type'],
                $row['name'],
                $row['source'],
                $row['platform'] ? 'platform' : 'legacy',
                implode(' / ', $counts),
                $row['declares'] === [] ? '—' : implode(', ', $row['declares']),
            ];
        }

        $this->table(
            ['Type', 'Module', 'Source', 'Config', 'Fields (own scope)', 'Manifest declares'],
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
