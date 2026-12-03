<?php

declare(strict_types=1);

namespace App\Services\Module;

use App\Contracts\ModuleValidationInterface;
use App\Models\Product;
use App\Models\Server;
use App\Support\Module\ModuleConfigSchema;
use App\Support\Module\ModuleCredentialStore;
use Illuminate\Support\Arr;

/**
 * Connects a module's declarative configuration to the server form.
 *
 * Modules without a platform schema return no fields and no descriptor, so the
 * controller keeps the legacy path untouched.
 */
final class ModuleConfigService
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleCredentialStore $store,
        private readonly ModuleConfigSchema $schema,
        private readonly ModuleOptionsResolver $options,
    ) {}

    /**
     * @param  array<string, mixed>  $current  Stored values, so a dynamic select
     *                                         keeps a value the source no longer
     *                                         returns.
     * @return list<array<string, mixed>>
     */
    public function productFields(string $type, array $current = []): array
    {
        $fields = $this->registry->productConfigFields($type);
        $module = $this->module($type);

        return $module !== null && $fields !== []
            ? $this->options->resolve($fields, $module, 'product:'.$type, $current)
            : $fields;
    }

    /**
     * Validate the product form for a module that declares a product schema.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> field => error
     */
    public function validateProduct(string $type, array $input, ?Product $product = null): array
    {
        $existing = $product !== null ? $this->productValues($product, $type) : [];
        $fields = $this->productFields($type, $existing);
        if ($fields === []) {
            return [];
        }

        $error = $this->schema->validate($fields, $input, 'module_config', $existing);
        if ($error !== null) {
            return ['module_config' => $error];
        }

        $module = $this->registry->getServerModule($type);
        if ($module instanceof ModuleValidationInterface) {
            $posted = is_array($input['module_config'] ?? null) ? $input['module_config'] : [];
            $extra = $module->validateConfig('product', $posted, $existing);
            if ($extra !== []) {
                return ['module_config' => (string) reset($extra)];
            }
        }

        return [];
    }

    /**
     * The product values visible to a module: the namespaced bag first, with a
     * fallback to the flat key of the same name for data written before the
     * platform.
     *
     * @return array<string, mixed>
     */
    public function productValues(Product $product, string $type): array
    {
        $config = $this->productConfig($product);
        $namespaced = is_array($config['modules'][$type] ?? null) ? $config['modules'][$type] : [];

        // Only field names are needed here: do not resolve dynamic options
        // (and call the panel) just to read stored values.
        foreach ($this->registry->productConfigFields($type) as $field) {
            $name = (string) $field['name'];
            if (array_key_exists($name, $namespaced)) {
                continue;
            }
            if (array_key_exists($name, $config)) {
                $namespaced[$name] = $config[$name];
            } elseif (Arr::has($config, $name)) {
                $namespaced[$name] = data_get($config, $name);
            }
        }

        return $namespaced;
    }

    /**
     * Persist the declared product fields under config_options.modules.<type>.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveProductConfig(Product $product, string $type, array $input): void
    {
        $config = $this->productConfig($product);
        $existing = $this->productValues($product, $type);
        $fields = $this->productFields($type, $existing);
        if ($fields === []) {
            return;
        }
        $posted = is_array($input['module_config'] ?? null) ? $input['module_config'] : [];

        $values = array_replace($existing, $this->schema->extract($fields, $posted, $existing, true));

        $modules = is_array($config['modules'] ?? null) ? $config['modules'] : [];
        $modules[$type] = $values;
        $config['modules'] = $modules;

        $product->update(['config_options' => $config]);
    }

    /**
     * @return array<string, mixed>
     */
    public function productConfig(Product $product): array
    {
        $config = $product->config_options;

        if (is_string($config)) {
            $decoded = json_decode($config, true);
            $config = is_array($decoded) ? $decoded : [];
        }

        return is_array($config) ? $config : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverFields(string $type, array $current = []): array
    {
        $fields = $this->registry->serverConfigFields($type);
        $module = $this->module($type);

        return $module !== null && $fields !== []
            ? $this->options->resolve($fields, $module, 'server:'.$type, $current)
            : $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public function serverDescriptor(string $type): array
    {
        return $this->registry->serverCredentialDescriptor($type);
    }

    /**
     * Validate the server form for a module that declares a schema.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> field => error
     */
    public function validateServer(string $type, array $input, ?Server $existing, bool $active): array
    {
        $errors = [];
        $existingSettings = $existing !== null ? (array) $existing->settings : [];
        $fields = $this->serverFields($type, $existingSettings);

        if ($fields !== []) {
            $error = $this->schema->validate($fields, $input, 'settings', $existingSettings);
            if ($error !== null) {
                $errors['settings'] = $error;
            }
        }

        $module = $this->registry->getServerModule($type);
        if ($module instanceof ModuleValidationInterface) {
            $posted = (array) ($input['settings'] ?? []);
            $existingSettings = $existing !== null ? (array) $existing->settings : [];
            $extra = $module->validateConfig('server', $posted, $existingSettings);
            if ($extra !== []) {
                $errors['settings'] = (string) reset($extra);
            }
        }

        $descriptor = $this->serverDescriptor($type);
        if ($descriptor === [] || ! $active) {
            return $errors;
        }

        foreach ($descriptor['fields'] ?? [] as $field) {
            if (! ($field['required'] ?? false)) {
                continue;
            }
            if ($this->credentialPresent($field, $type, $input, $existing)) {
                continue;
            }

            $errors['credentials.'.$field['key']] = __('admin.servers.credentials_required', [
                'field' => $field['label'] !== '' ? $field['label'] : $field['key'],
            ]);
        }

        return $errors;
    }

    /**
     * Extract storable settings for a module that declares a schema.
     *
     * @param  array<string, mixed>  $input  The settings bag from the form.
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public function extractServerSettings(string $type, array $input, array $existing): array
    {
        $fields = $this->serverFields($type, $existing);
        if ($fields === []) {
            return $existing;
        }

        return array_replace($existing, $this->schema->extract($fields, $input, $existing));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveStoreCredentials(Server $server, string $type, array $input): void
    {
        $descriptor = $this->serverDescriptor($type);
        if ($descriptor === []) {
            return;
        }

        $posted = is_array($input['credentials'] ?? null) ? $input['credentials'] : [];

        foreach ($descriptor['fields'] ?? [] as $field) {
            if (! ($field['store'] ?? false)) {
                continue;
            }

            $this->store->put(
                'server',
                (int) $server->getKey(),
                strtolower(trim($type)),
                (string) $field['key'],
                $posted[$field['key']] ?? null,
            );
        }
    }

    private function module(string $type): ?object
    {
        $type = strtolower(trim($type));
        if ($type === '') {
            return null;
        }

        try {
            return $this->registry->getServerModule($type);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $input
     */
    private function credentialPresent(array $field, string $type, array $input, ?Server $existing): bool
    {
        $column = $field['column'] ?? null;
        if ($column !== null) {
            $posted = $input[$column] ?? null;
            if ($posted !== null && trim((string) $posted) !== '') {
                return true;
            }

            $stored = $existing?->getAttribute($column);

            return $stored !== null && trim((string) $stored) !== '';
        }

        $posted = is_array($input['credentials'] ?? null) ? ($input['credentials'][$field['key']] ?? null) : null;
        if ($posted !== null && trim((string) $posted) !== '') {
            return true;
        }

        return $existing !== null && $this->store->has(
            'server',
            (int) $existing->getKey(),
            strtolower(trim($type)),
            (string) $field['key'],
        );
    }
}
