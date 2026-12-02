<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ModuleMigrationStatusTest extends TestCase
{
    public function test_it_reports_the_platform_and_legacy_modules(): void
    {
        $this->artisan('module:migration-status')
            ->expectsOutputToContain('proxmox')
            ->expectsOutputToContain('platform')
            ->assertSuccessful();
    }

    public function test_it_can_limit_the_report_to_one_type(): void
    {
        $this->artisan('module:migration-status', ['--type' => 'gateway'])
            ->expectsOutputToContain('stripe')
            ->assertSuccessful();
    }
}
