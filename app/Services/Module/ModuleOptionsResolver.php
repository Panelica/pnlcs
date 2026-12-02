<?php

namespace App\Services\Module;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves `options_source` fields declared by a module.
 *
 * A module names a method that returns [value => label]; the platform calls
 * it, caps and normalises the answer, and caches it briefly. A failing source
 * never breaks the form: the static options stay and the failure is cached
 * briefly so a dead panel is not called on every request.
 */
final class ModuleOptionsResolver
{
    public const MAX_OPTIONS = 200;

    public const TTL_SECONDS = 300;

    public const FAILURE_TTL_SECONDS = 30;

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $current  Stored values, so a select keeps
     *                                         a value the live source no longer
     *                                         returns.
     * @return list<array<string, mixed>>
     */
    public function resolve(array $fields, object $module, string $scopeKey, array $current = []): array
    {
        // CLI commands (module:check, migrations) must stay offline; the test
        // suite still exercises the resolver.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return $fields;
        }

        foreach ($fields as $index => $field) {
            $source = trim((string) ($field['options_source'] ?? ''));
            if ($source === '') {
                continue;
            }
            if (! is_callable([$module, $source])) {
                Log::warning('Module options source is not callable', [
                    'module' => $module::class,
                    'source' => $source,
                ]);

                continue;
            }

            $options = $this->options($module, $source, $scopeKey);
            if ($options !== []) {
                $field['options'] = array_replace((array) ($field['options'] ?? []), $options);
            }

            if (in_array($field['type'] ?? '', ['select', 'multiselect'], true)) {
                $field['options'] = $this->keepCurrent($field, $current);
            }

            $fields[$index] = $field;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $current
     * @return array<string|int, string>
     */
    private function keepCurrent(array $field, array $current): array
    {
        $options = is_array($field['options'] ?? null) ? $field['options'] : [];
        $value = data_get($current, (string) $field['name']);
        $values = is_array($value) ? $value : [$value];

        foreach ($values as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '' && ! array_key_exists($item, $options)) {
                $options[$item] = $item;
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function options(object $module, string $source, string $scopeKey): array
    {
        $cacheKey = 'module-options:'.sha1($module::class.'|'.$source.'|'.$scopeKey);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $result = $module->{$source}();
        } catch (Throwable $exception) {
            Log::warning('Module options source failed', [
                'module' => $module::class,
                'source' => $source,
                'error' => $exception::class,
            ]);
            Cache::put($cacheKey, [], self::FAILURE_TTL_SECONDS);

            return [];
        }

        $options = [];
        if (is_array($result)) {
            foreach ($result as $value => $label) {
                if (! is_scalar($value) || ! is_scalar($label)) {
                    continue;
                }
                $value = trim((string) $value);
                $label = trim((string) $label);
                if ($value === '' || $label === '') {
                    continue;
                }
                $options[$value] = $label;
                if (count($options) >= self::MAX_OPTIONS) {
                    break;
                }
            }
        }

        Cache::put($cacheKey, $options, $options === [] ? self::FAILURE_TTL_SECONDS : self::TTL_SECONDS);

        return $options;
    }
}
