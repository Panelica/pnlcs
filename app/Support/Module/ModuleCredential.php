<?php

declare(strict_types=1);

namespace App\Support\Module;

use InvalidArgumentException;

/**
 * A module's credential declaration, normalised.
 *
 * A credential is a secret the module needs to reach its remote system. It is
 * declared separately from ordinary settings so the platform can encrypt it,
 * never render it back, and redact it from logs. Each field either maps to an
 * existing encrypted server column or to the platform's encrypted store.
 */
final class ModuleCredential
{
    /** Supported credential kinds. */
    public const KINDS = ['api_key', 'bearer', 'token', 'username_password', 'none', 'custom'];

    /** Existing encrypted server columns a field may map to. */
    public const COLUMNS = ['username', 'password', 'access_hash'];

    private const KEY_PATTERN = '/^[A-Za-z0-9_.-]{1,32}$/';

    /**
     * @param  array<string, mixed>  $requirement
     * @return array{
     *     kind: string,
     *     required: bool,
     *     label: string,
     *     fields: list<array{key: string, label: string, column: string|null, store: bool, required: bool}>
     * }
     */
    public static function normalize(array $requirement): array
    {
        $kind = strtolower(trim((string) ($requirement['kind'] ?? 'none')));
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unsupported module credential kind [{$kind}].");
        }

        $required = $kind !== 'none' && (bool) ($requirement['required'] ?? true);
        $label = trim((string) ($requirement['label'] ?? ''));

        $declared = $requirement['fields'] ?? [];
        if (! is_array($declared)) {
            throw new InvalidArgumentException('Module credential fields must be a list.');
        }

        $fields = [];
        $seen = [];

        foreach ($declared as $field) {
            if (is_string($field)) {
                $field = ['key' => $field];
            }
            if (! is_array($field)) {
                throw new InvalidArgumentException('Every module credential field must be an array or a key.');
            }

            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '' || preg_match(self::KEY_PATTERN, $key) !== 1) {
                throw new InvalidArgumentException("Invalid module credential field [{$key}].");
            }
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("Duplicate module credential field [{$key}].");
            }

            $column = strtolower(trim((string) ($field['column'] ?? '')));
            if ($column !== '' && ! in_array($column, self::COLUMNS, true)) {
                throw new InvalidArgumentException(
                    "A credential field [{$key}] may map only to: ".implode(', ', self::COLUMNS).'.',
                );
            }

            $fields[] = [
                'key' => $key,
                'label' => trim((string) ($field['label'] ?? $key)),
                'column' => $column === '' ? null : $column,
                // A field without a column is kept in the encrypted store.
                'store' => $column === '',
                'required' => $required && (bool) ($field['required'] ?? true),
            ];

            $seen[$key] = true;
        }

        if ($kind !== 'none' && $required && $fields === []) {
            throw new InvalidArgumentException(
                "A required [{$kind}] credential must declare at least one field.",
            );
        }

        return [
            'kind' => $kind,
            'required' => $required,
            'label' => $label,
            'fields' => $fields,
        ];
    }

    /**
     * The descriptor for a module that declares no credential at all.
     *
     * @return array{kind: string, required: bool, label: string, fields: list<array<string, mixed>>}
     */
    public static function none(): array
    {
        return ['kind' => 'none', 'required' => false, 'label' => '', 'fields' => []];
    }

    /**
     * @param  array{fields?: list<array<string, mixed>>}  $descriptor
     * @return list<string>
     */
    public static function secretKeys(array $descriptor): array
    {
        return array_map(
            static fn (array $field): string => (string) $field['key'],
            $descriptor['fields'] ?? [],
        );
    }

    /**
     * @param  array{fields?: list<array<string, mixed>>}  $descriptor
     * @return list<string>
     */
    public static function columns(array $descriptor): array
    {
        $columns = [];
        foreach ($descriptor['fields'] ?? [] as $field) {
            if (is_string($field['column'] ?? null) && $field['column'] !== '') {
                $columns[] = $field['column'];
            }
        }

        return array_values(array_unique($columns));
    }
}
