<?php

declare(strict_types=1);

namespace Tests\Fixtures\LegacyUsage;

use App\Contracts\ServerModuleInterface;
use App\Models\Server;
use App\Models\Service;

/**
 * A module that reports usage the way modules did before the platform: one
 * `liveUsage()` method and no declared metrics.
 *
 * Every panel module PNLCS ships declares its metrics now, so nothing in the
 * product exercises that path any more - but it is still what a module written
 * against 1.x does, and the service page still has to draw the fixed tiles for
 * it. This fixture keeps that covered. It is never installed.
 */
final class LegacyUsageModule implements ServerModuleInterface
{
    public function create(Service $service): array
    {
        return ['success' => true, 'message' => 'created'];
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return ['success' => true, 'message' => 'suspended'];
    }

    public function unsuspend(Service $service): array
    {
        return ['success' => true, 'message' => 'unsuspended'];
    }

    public function terminate(Service $service): array
    {
        return ['success' => true, 'message' => 'terminated'];
    }

    public function changePassword(Service $service, string $newPassword): array
    {
        return ['success' => true, 'message' => 'password changed'];
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return ['success' => true, 'message' => 'package changed'];
    }

    public function usageUpdate(Server $server): array
    {
        return ['updated' => 0, 'errors' => 0];
    }

    public function testConnection(Server $server): bool
    {
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getConfigFields(): array
    {
        return [];
    }

    public function getModuleName(): string
    {
        return 'legacyusage';
    }

    /**
     * What the service page reads when a module declares no metrics.
     *
     * @return array<string, mixed>
     */
    public function liveUsage(Service $service): array
    {
        return ['available' => true, 'disk' => ['used_mb' => 1, 'limit_mb' => 10]];
    }
}
