<?php

declare(strict_types=1);

namespace App\Support\Module;

use App\Models\ModuleCredential;

/**
 * Encrypted storage for module credentials that do not map to a standard
 * encrypted server column.
 *
 * A blank value means "leave the stored secret alone", matching the form
 * promise. Values are encrypted by the model cast and never returned to a
 * rendered form.
 */
final class ModuleCredentialStore
{
    public function get(string $ownerType, int $ownerId, string $module, string $key): ?string
    {
        $row = ModuleCredential::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('module', $module)
            ->where('key', $key)
            ->first();

        return $row?->value !== null && $row->value !== '' ? (string) $row->value : null;
    }

    /**
     * @return array<string, string>
     */
    public function values(string $ownerType, int $ownerId, string $module): array
    {
        return ModuleCredential::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('module', $module)
            ->get()
            ->mapWithKeys(static fn (ModuleCredential $row): array => [(string) $row->key => (string) $row->value])
            ->all();
    }

    public function has(string $ownerType, int $ownerId, string $module, string $key): bool
    {
        return $this->get($ownerType, $ownerId, $module, $key) !== null;
    }

    /**
     * Store a value. A blank value keeps the current one; there is no
     * "delete" path because a form never sends one on purpose.
     */
    public function put(string $ownerType, int $ownerId, string $module, string $key, mixed $value): void
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return;
        }

        ModuleCredential::query()->updateOrCreate(
            [
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'module' => $module,
                'key' => $key,
            ],
            ['value' => (string) $value],
        );
    }

    public function forget(string $ownerType, int $ownerId, string $module): void
    {
        ModuleCredential::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('module', $module)
            ->delete();
    }
}
