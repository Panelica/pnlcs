<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Service;

/**
 * The resources a module reports, split into declaration and reading.
 *
 * `metrics()` is the declaration: what to show, in which unit and order. It is
 * safe to call at render or validate time. `snapshot()` performs I/O for one
 * service and is called only by the poller (and by the live-usage endpoint),
 * never while a form is rendered.
 *
 * A metric may name a legacy services column (`legacy_used`, `legacy_limit`)
 * so modules that still feed billing keep disk/bandwidth in sync.
 */
interface UsageProvider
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
    public function metrics(): array;

    /**
     * Whole numbers are what is kept: a fraction is rounded to the nearest
     * one (99.6 % becomes 100).
     *
     * @return array<string, array{used: int|float|null, limit?: int|float|null}>
     */
    public function snapshot(Service $service): array;
}
