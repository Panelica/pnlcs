<?php

namespace App\Services\Module;

use App\Contracts\UsageProvider;
use App\Models\Service;
use App\Models\ServiceUsageMetric;
use Illuminate\Support\Facades\Lang;
use Throwable;

/**
 * Normalises the metrics a module declares, reads a snapshot and stores it.
 *
 * The declaration is static (labels, units, order, optional legacy columns);
 * the snapshot is the current reading. Only numeric values are stored, and a
 * legacy column is written in the platform's unit (MB for disk/bandwidth).
 */
final class ModuleUsage
{
    public const MAX_METRICS = 12;

    private const UNITS = ['bytes', 'count', 'percent'];

    private const LEGACY_COLUMNS = ['disk_usage', 'disk_limit', 'bw_usage', 'bw_limit'];

    public function __construct(private readonly ModuleManifestResolver $manifests) {}

    /**
     * The usage declaration a module exposes, whether it comes from its
     * manifest or from the legacy ModuleUsageInterface shim.
     */
    public function provider(object $module): ?UsageProvider
    {
        return $this->manifests->for($module)->usage;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function metrics(object $module): array
    {
        $provider = $this->provider($module);
        if ($provider === null) {
            return [];
        }

        try {
            $declared = $provider->metrics();
        } catch (Throwable) {
            return [];
        }
        if (! is_array($declared)) {
            return [];
        }

        $metrics = [];
        foreach ($declared as $metric) {
            if (! is_array($metric)) {
                continue;
            }
            $key = trim((string) ($metric['key'] ?? ''));
            if ($key === '' || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $key) !== 1 || isset($metrics[$key])) {
                continue;
            }
            $unit = strtolower(trim((string) ($metric['unit'] ?? 'count')));
            if (! in_array($unit, self::UNITS, true)) {
                $unit = 'count';
            }
            $icon = trim((string) ($metric['icon'] ?? ''));
            $iconClient = trim((string) ($metric['icon_client'] ?? ''));
            $entry = [
                'key' => $key,
                'label' => trim((string) ($metric['label'] ?? $key)) ?: $key,
                'unit' => $unit,
                'icon' => $icon !== '' ? mb_substr($icon, 0, 64) : null,
                'icon_client' => $iconClient !== '' ? mb_substr($iconClient, 0, 64) : null,
                'order' => (int) ($metric['order'] ?? count($metrics)),
            ];
            foreach (['legacy_used', 'legacy_limit'] as $legacyKey) {
                $column = trim((string) ($metric[$legacyKey] ?? ''));
                if (in_array($column, self::LEGACY_COLUMNS, true)) {
                    $entry[$legacyKey] = $column;
                }
            }
            $metrics[$key] = $entry;
            if (count($metrics) >= self::MAX_METRICS) {
                break;
            }
        }

        return array_values($metrics);
    }

    /**
     * @return array<string, array{used: int|null, limit: int|null}>
     */
    public function snapshot(object $module, Service $service): array
    {
        $provider = $this->provider($module);
        if ($provider === null) {
            return [];
        }

        try {
            $snapshot = $provider->snapshot($service);
        } catch (Throwable) {
            return [];
        }
        if (! is_array($snapshot)) {
            return [];
        }

        $clean = [];
        foreach ($snapshot as $key => $values) {
            if (! is_array($values)) {
                continue;
            }
            $used = $values['used'] ?? null;
            $limit = $values['limit'] ?? null;
            $clean[(string) $key] = [
                'used' => $this->whole($used),
                'limit' => $this->whole($limit),
            ];
        }

        return $clean;
    }

    /**
     * Usage is kept in whole numbers (bytes, a count, a percentage), so a
     * fraction is rounded to the nearest one. It used to be cut off: a
     * module reporting 99.6 % was shown at 99, and 0.6 at nothing.
     */
    private function whole(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))
            ? (int) $value
            : (int) round((float) $value);
    }

    /**
     * Store one snapshot and keep the legacy billing columns in sync.
     *
     * @param  list<array<string, mixed>>  $metrics
     * @param  array<string, array{used: int|null, limit: int|null}>  $snapshot
     */
    public function persist(Service $service, array $metrics, array $snapshot): int
    {
        $now = now();
        $written = 0;
        $legacy = [];

        foreach ($metrics as $metric) {
            $key = (string) $metric['key'];
            if (! array_key_exists($key, $snapshot)) {
                continue;
            }
            $values = $snapshot[$key];
            $used = $values['used'];
            $limit = $values['limit'];

            // A metric the module reported as unknown still updates the row:
            // otherwise the old value (and an old icon) would stay on screen.
            ServiceUsageMetric::query()->updateOrCreate(
                ['service_id' => $service->id, 'metric_key' => $key],
                [
                    'label' => (string) $metric['label'],
                    'unit' => (string) $metric['unit'],
                    'icon' => $metric['icon'] ?? null,
                    'icon_client' => $metric['icon_client'] ?? null,
                    'sort_order' => (int) $metric['order'],
                    'used' => $used,
                    'limit' => $limit,
                    'measured_at' => $now,
                ],
            );
            $written++;

            foreach (['legacy_used' => $used, 'legacy_limit' => $limit] as $source => $value) {
                $column = $metric[$source] ?? null;
                if ($column === null || $value === null) {
                    continue;
                }
                $legacy[$column] = (string) $metric['unit'] === 'bytes'
                    ? $this->toMegabytes((int) $value, $source === 'legacy_used')
                    : (int) $value;
            }
        }

        if ($legacy !== []) {
            foreach ($legacy as $column => $value) {
                $service->setAttribute($column, $value);
            }
            $service->save();
        }

        return $written;
    }

    /**
     * The payload the customer strip renders: translated labels, raw units and
     * the legacy disk/bandwidth shape kept for older modules.
     *
     * @return array<string, mixed>
     */
    public function livePayload(object $module, Service $service): array
    {
        $metrics = $this->metrics($module);
        if ($metrics === []) {
            return ['available' => false];
        }
        $snapshot = $this->snapshot($module, $service);
        if ($snapshot === []) {
            return ['available' => false];
        }

        $payload = ['available' => true, 'metrics' => []];
        $counts = [];

        foreach ($metrics as $metric) {
            $key = (string) $metric['key'];
            if (! array_key_exists($key, $snapshot)) {
                continue;
            }
            $used = $snapshot[$key]['used'];
            $limit = $snapshot[$key]['limit'];
            $payload['metrics'][] = [
                'key' => $key,
                'label' => $this->label((string) $metric['label']),
                'unit' => $metric['unit'],
                'icon' => $metric['icon'],
                'icon_client' => $metric['icon_client'] ?? null,
                'used' => $used,
                'limit' => $limit,
                'percent' => $used !== null && $limit !== null && $limit > 0
                    ? round($used / $limit * 100, 2)
                    : null,
            ];

            if ($key === 'disk' && $metric['unit'] === 'bytes') {
                $payload['disk'] = [
                    'used_mb' => $this->toMegabytes((int) ($used ?? 0), true),
                    'quota_mb' => $this->toMegabytes((int) ($limit ?? 0), false),
                ];
            }
            if ($key === 'bandwidth' && $metric['unit'] === 'bytes') {
                $payload['bandwidth'] = ['used_mb' => $this->toMegabytes((int) ($used ?? 0), true)];
            }

            // The strip's legacy keys, derived from the same metrics, so a
            // module that moved onto the provider keeps the response shape the
            // page and older clients already read.
            if ($metric['unit'] === 'count' && in_array($key, ['domains', 'emails', 'ftp', 'databases'], true)) {
                $counts[$key] = $used;
            }
            if ($key === 'cpu' && $metric['unit'] === 'percent') {
                $payload['cpu'] = ['percent' => $used];
            }
            if ($key === 'ram' && $metric['unit'] === 'bytes') {
                $payload['ram'] = [
                    'used_mb' => $this->toMegabytes((int) ($used ?? 0), true),
                    'limit_mb' => $this->toMegabytes((int) ($limit ?? 0), false),
                    'percent' => $used !== null && $limit !== null && $limit > 0
                        ? round($used / $limit * 100, 1)
                        : 0,
                ];
            }
        }

        if ($counts !== []) {
            $payload['counts'] = $counts;
        }

        return $payload;
    }

    private function label(string $label): string
    {
        // Only a translation that is text: on a case-insensitive filesystem
        // (macOS) a word like "Messages" also finds the lang file messages.php.
        $translated = Lang::has($label) ? __($label) : $label;

        return is_string($translated) ? $translated : $label;
    }

    private function toMegabytes(int $bytes, bool $used): int
    {
        if ($bytes <= 0) {
            return 0;
        }

        return $used
            ? (int) max(1, ceil($bytes / 1048576))
            : (int) round($bytes / 1048576);
    }
}
