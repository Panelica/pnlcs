<?php

namespace App\Contracts;

use App\Models\Service;

/**
 * @deprecated since 1.35, use ModuleManifestInterface with a UsageProvider.
 *             This interface stays as a thin shim in 1.x and is removed in 2.0;
 *             the platform reads usage through UsageProvider either way.
 *
 * Optional declaration of the resources a module reports.
 *
 * `usageMetrics()` is the static declaration: what to show, in which unit and
 * order. `usageSnapshot()` reads the current values for one service. The
 * platform stores the latest snapshot (one row per metric in
 * service_usage_metrics, replaced on each reading; no history is kept)
 * and renders it on the staff and customer service pages.
 *
 * A metric may name a legacy services column (`legacy_used`, `legacy_limit`)
 * so modules that still feed billing keep disk/bw in sync.
 */
interface ModuleUsageInterface
{
    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     unit: 'bytes'|'count'|'percent',
     *     icon?: string,
     *     icon_client?: string,
     *     order?: int,
     *     legacy_used?: string,
     *     legacy_limit?: string
     * }>
     */
    public function usageMetrics(): array;

    /**
     * Whole numbers are what is kept: a fraction is rounded to the nearest
     * one (99.6 % becomes 100).
     *
     * @return array<string, array{used: int|float|null, limit?: int|float|null}>
     */
    public function usageSnapshot(Service $service): array;
}
