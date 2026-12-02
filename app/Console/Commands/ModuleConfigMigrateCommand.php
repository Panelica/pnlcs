<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Module\ModuleConfigService;
use App\Support\Module\ModuleConfigSchema;
use Illuminate\Console\Command;

class ModuleConfigMigrateCommand extends Command
{
    protected $signature = 'module:migrate-config
        {module : Module name, for example acmecloud}
        {--scope=product : Configuration scope (only product is supported)}
        {--apply : Write the namespaced values; without it the command only reports}';

    protected $description = 'Copy legacy module configuration into the platform namespace';

    public function handle(ModuleConfigService $service, ModuleConfigSchema $schema): int
    {
        $module = strtolower(trim((string) $this->argument('module')));
        $scope = strtolower(trim((string) $this->option('scope')));

        if ($scope !== 'product') {
            $this->error('Only the product scope is supported by this command.');

            return self::FAILURE;
        }

        $fields = $service->productFields($module);
        if ($fields === []) {
            $this->error("Module [{$module}] does not declare a product schema.");

            return self::FAILURE;
        }

        $products = Product::query()
            ->whereRaw('LOWER(COALESCE(server_type, \'\')) = ?', [$module])
            ->orderBy('id')
            ->get();

        $apply = (bool) $this->option('apply');
        $changed = 0;

        foreach ($products as $product) {
            $config = $service->productConfig($product);
            $namespaced = is_array($config['modules'][$module] ?? null) ? $config['modules'][$module] : [];
            $values = $service->productValues($product, $module);

            $extracted = $schema->extract($fields, $values, $namespaced, true);
            $merged = array_replace_recursive($namespaced, $extracted);

            if ($merged === $namespaced) {
                continue;
            }
            $changed++;

            if (! $apply) {
                $this->line(sprintf(
                    'product #%d %s: %s',
                    $product->id,
                    (string) $product->name,
                    implode(', ', array_keys($extracted)),
                ));

                continue;
            }

            $config['modules'][$module] = $merged;
            $product->update(['config_options' => $config]);
            $this->line(sprintf('product #%d %s: migrated', $product->id, (string) $product->name));
        }

        $this->info(sprintf(
            '%d product(s) scanned, %d with legacy values%s.',
            $products->count(),
            $changed,
            $apply ? ' migrated' : ' (dry run; pass --apply to write)',
        ));

        return self::SUCCESS;
    }
}
