<?php

declare(strict_types=1);

namespace App\Support\Module;

use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Declarative module configuration: normalisation, validation, extraction and
 * masking.
 *
 * A schema is a list of fields. The platform normalises it once, then uses the
 * same normalised list to validate a submitted form, extract storable values
 * and mask secrets in rendered output.
 */
final class ModuleConfigSchema
{
    /** More fields than any module needs; anything past it is a broken manifest. */
    public const MAX_FIELDS = 64;

    /** Bound on a static option list. */
    public const MAX_OPTIONS = 200;

    /** Field names: letters, digits, underscore, dot (nesting) and dash. */
    private const NAME_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    public const TYPES = [
        'text', 'textarea', 'int', 'integer', 'bool', 'boolean',
        'select', 'multiselect', 'url', 'email', 'bytes', 'date',
        'password', 'secret',
    ];

    private const SECRET_TYPES = ['password', 'secret'];

    private const BOOL_TYPES = ['bool', 'boolean'];

    public function __construct(private readonly ?ValidationFactory $validator = null) {}

    /**
     * Validate the declaration and return a normalised field list.
     *
     * @param  array<int, mixed>  $fields
     * @return list<array<string, mixed>>
     */
    public function normalize(array $fields, ConfigScope $scope): array
    {
        if (count($fields) > self::MAX_FIELDS) {
            throw new InvalidArgumentException(
                'A module schema may declare at most '.self::MAX_FIELDS.' fields.',
            );
        }

        $normalised = [];
        $seen = [];

        foreach (array_values($fields) as $index => $field) {
            if (! is_array($field)) {
                throw new InvalidArgumentException('Every module schema field must be an array.');
            }

            $name = trim((string) ($field['name'] ?? ''));
            if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException("Invalid module config field name [{$name}].");
            }
            if (isset($seen[$name])) {
                throw new InvalidArgumentException("Duplicate module config field [{$name}].");
            }

            $type = strtolower(trim((string) ($field['type'] ?? 'text')));
            if (! in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException("Unsupported module config type [{$type}] for field [{$name}].");
            }

            $secret = (bool) ($field['secret'] ?? in_array($type, self::SECRET_TYPES, true));
            if ($secret && ! $scope->allowsSecrets()) {
                throw new InvalidArgumentException(
                    "A secret field [{$name}] is not allowed in the {$scope->value} scope; declare it as a credential.",
                );
            }

            $options = $this->normalizeOptions($field['options'] ?? [], $name);
            $rules = $field['rules'] ?? [];
            if (! is_array($rules)) {
                throw new InvalidArgumentException("Rules for module config field [{$name}] must be a list.");
            }

            $visibleIf = $this->normalizeVisibleIf($field['visible_if'] ?? null, $name);

            $normalised[] = [
                'name' => $name,
                'label' => trim((string) ($field['label'] ?? $name)),
                'type' => $type,
                'default' => $field['default'] ?? null,
                'required' => (bool) ($field['required'] ?? false),
                'secret' => $secret,
                'options' => $options,
                'rules' => array_values(array_map(static fn (mixed $rule): string => (string) $rule, $rules)),
                'visible_if' => $visibleIf,
                'description' => trim((string) ($field['description'] ?? '')),
                'placeholder' => trim((string) ($field['placeholder'] ?? '')),
                'group' => trim((string) ($field['group'] ?? '')),
                'order' => (int) ($field['order'] ?? 0),
                'read_only' => (bool) ($field['read_only'] ?? false),
                'options_source' => trim((string) ($field['options_source'] ?? '')),
                '_index' => $index,
            ];

            $seen[$name] = true;
        }

        usort(
            $normalised,
            static fn (array $a, array $b): int => [$a['order'], $a['_index']] <=> [$b['order'], $b['_index']],
        );

        foreach ($normalised as &$field) {
            unset($field['_index']);
        }
        unset($field);

        return $normalised;
    }

    /**
     * Validate submitted input against a normalised schema.
     *
     * Dotted field names accept both shapes: a flat key
     * ("limits.quota_bytes") and a nested array ("limits" => ["quota_bytes"]).
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing  Stored values, used to keep blank secrets.
     */
    public function validate(array $fields, array $input, string $prefix, array $existing = []): ?string
    {
        $posted = $this->postedBag($input, $prefix);
        $values = [];
        $rules = [];

        foreach ($fields as $field) {
            [$present, $value] = $this->value($posted, (string) $field['name']);
            if (! $this->visible($field, array_merge($existing, $values))) {
                continue;
            }

            // A read-only field is shown, not taken from the form.
            if ($field['read_only'] ?? false) {
                continue;
            }

            $stored = $this->stored($existing, (string) $field['name']);
            $hasStored = ! $this->isBlank($stored);
            if ($field['secret'] && (! $present || $this->isBlank($value)) && $hasStored) {
                continue; // blank secret means "keep the stored value"
            }

            if ($present) {
                data_set($values, (string) $field['name'], $value);
            }

            $key = $this->ruleKey($prefix, (string) $field['name']);

            if (in_array($field['type'], self::BOOL_TYPES, true)) {
                // An unticked checkbox posts nothing; absence is a valid false.
            } elseif ($field['required'] && (! $present || $this->isBlank($value))) {
                // A field the form did not carry may still be satisfied by the
                // stored value; a field it did carry empty is a clearing attempt.
                if ($present || ! $hasStored) {
                    $rules[$key][] = 'required';

                    continue;
                }
            }

            if ($present || $field['required']) {
                // An optional field left empty is a request to clear it, not a
                // value that must satisfy the field's type rules.
                if (! $field['required'] && $this->isBlank($value)) {
                    continue;
                }

                foreach ($this->typeRules($field) as $rule) {
                    $rules[$key][] = $rule;
                }
                if ($field['type'] === 'multiselect') {
                    $rules[$key.'.*'][] = $this->inRule($field);
                }
                foreach ($field['rules'] as $rule) {
                    $rules[$key][] = $rule;
                }
            }
        }

        if ($rules === []) {
            return null;
        }

        $validator = ($this->validator ?? app(ValidationFactory::class))->make(
            [$prefix => $values],
            $rules,
        );

        return $validator->fails() ? (string) $validator->errors()->first() : null;
    }

    /**
     * Extract only declared, visible values in their storable shape.
     *
     * A blank secret is omitted so the caller can merge with the stored value.
     * An absent boolean is stored as false (an unticked checkbox).
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public function extract(array $fields, array $input, array $existing = [], bool $nested = false): array
    {
        $posted = $this->postedBag($input, '');
        $result = [];
        $context = $existing;

        foreach ($fields as $field) {
            $name = (string) $field['name'];
            if (! $this->visible($field, $context)) {
                continue;
            }

            // Read-only: whatever was posted (a forged value, or nothing for a
            // disabled checkbox, which would otherwise be stored as false) is
            // not saved. The caller keeps the stored value.
            if ($field['read_only'] ?? false) {
                continue;
            }

            [$present, $value] = $this->value($posted, $name);

            if ($field['secret'] && (! $present || $this->isBlank($value))) {
                continue;
            }

            if (! $present) {
                if (in_array($field['type'], self::BOOL_TYPES, true)) {
                    $value = false;
                } else {
                    continue;
                }
            }

            $value = $this->coerce($field, $value);
            $context[$name] = $value;

            if ($nested) {
                data_set($result, $name, $value);
            } else {
                $result[$name] = $value;
            }
        }

        return $result;
    }

    /**
     * Replace secret values before anything is rendered or logged.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function mask(array $fields, array $values): array
    {
        foreach ($fields as $field) {
            if (! $field['secret']) {
                continue;
            }
            if (array_key_exists((string) $field['name'], $values)) {
                $values[$field['name']] = null;
            }
            $flat = str_replace('.', '_', (string) $field['name']);
            if (array_key_exists($flat, $values)) {
                $values[$flat] = null;
            }
        }

        return $values;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<string>
     */
    public function secretNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            if ($field['secret']) {
                $names[] = (string) $field['name'];
            }
        }

        return $names;
    }

    /**
     * The bag the form posted: the prefixed array when present, otherwise the
     * whole input (server forms post a flat settings bag).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function postedBag(array $input, string $prefix): array
    {
        if ($prefix !== '' && isset($input[$prefix]) && is_array($input[$prefix])) {
            return $input[$prefix];
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $posted
     * @return array{0: bool, 1: mixed}
     */
    private function value(array $posted, string $name): array
    {
        if (array_key_exists($name, $posted)) {
            return [true, $posted[$name]];
        }
        if (Arr::has($posted, $name)) {
            return [true, data_get($posted, $name)];
        }

        return [false, null];
    }

    /**
     * @param  array<string, mixed>  $existing
     */
    private function stored(array $existing, string $name): mixed
    {
        if (array_key_exists($name, $existing)) {
            return $existing[$name];
        }

        return Arr::has($existing, $name) ? data_get($existing, $name) : null;
    }

    /**
     * @return array<string, string>
     */
    private function normalizeOptions(mixed $options, string $field): array
    {
        if (! is_array($options)) {
            throw new InvalidArgumentException("Options for module config field [{$field}] must be an array.");
        }
        if (count($options) > self::MAX_OPTIONS) {
            throw new InvalidArgumentException(
                "Field [{$field}] may declare at most ".self::MAX_OPTIONS.' options.',
            );
        }

        $clean = [];
        foreach ($options as $key => $label) {
            $clean[(string) $key] = is_scalar($label) ? (string) $label : (string) $key;
        }

        return $clean;
    }

    /**
     * @return array{field: string, equals?: mixed, in?: list<mixed>}|null
     */
    private function normalizeVisibleIf(mixed $visibleIf, string $field): ?array
    {
        if ($visibleIf === null) {
            return null;
        }
        if (! is_array($visibleIf) || ! isset($visibleIf['field'])) {
            throw new InvalidArgumentException("visible_if for field [{$field}] must name a field.");
        }

        $condition = trim((string) $visibleIf['field']);
        if ($condition === '' || preg_match(self::NAME_PATTERN, $condition) !== 1) {
            throw new InvalidArgumentException("visible_if for field [{$field}] names an invalid field.");
        }

        if (array_key_exists('equals', $visibleIf)) {
            return ['field' => $condition, 'equals' => $visibleIf['equals']];
        }
        if (isset($visibleIf['in']) && is_array($visibleIf['in'])) {
            return ['field' => $condition, 'in' => array_values($visibleIf['in'])];
        }

        throw new InvalidArgumentException("visible_if for field [{$field}] needs equals or in.");
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function typeRules(array $field): array
    {
        return match ($field['type']) {
            'int', 'integer', 'bytes' => ['integer'],
            'bool', 'boolean' => ['boolean'],
            'url' => ['url'],
            'email' => ['email'],
            'date' => ['date'],
            'select' => $this->selectRules($field),
            'multiselect' => ['array'],
            default => [],
        };
    }

    /**
     * A dynamic select whose source returned nothing accepts the stored value
     * instead of rejecting every submission: the panel may simply be offline.
     *
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function selectRules(array $field): array
    {
        $dynamic = trim((string) ($field['options_source'] ?? '')) !== '';
        if ($dynamic && (array) ($field['options'] ?? []) === []) {
            return [];
        }

        return [$this->inRule($field)];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function inRule(array $field): mixed
    {
        return Rule::in(array_map('strval', array_keys($field['options'])));
    }

    private function ruleKey(string $prefix, string $name): string
    {
        return $prefix === '' ? $name : $prefix.'.'.$name;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function coerce(array $field, mixed $value): mixed
    {
        return match ($field['type']) {
            'int', 'integer', 'bytes' => $value === '' || $value === null ? null : (int) $value,
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'multiselect' => is_array($value)
                ? array_values(array_map(static fn (mixed $item): string => trim((string) $item), $value))
                : [],
            default => trim((string) $value),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $context
     */
    private function visible(array $field, array $context): bool
    {
        $condition = $field['visible_if'] ?? null;
        if (! is_array($condition) || ! isset($condition['field'])) {
            return true;
        }

        $actual = data_get($context, (string) $condition['field']);

        if (array_key_exists('equals', $condition)) {
            return $this->looseEquals($actual, $condition['equals']);
        }

        foreach ((array) ($condition['in'] ?? []) as $candidate) {
            if ($this->looseEquals($actual, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function looseEquals(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b)) {
            return filter_var($a, FILTER_VALIDATE_BOOLEAN) === filter_var($b, FILTER_VALIDATE_BOOLEAN);
        }

        return (string) $a === (string) $b;
    }
}
