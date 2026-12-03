<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Domain;
use Tests\TestCase;

final class AdminDomainActionsUiTest extends TestCase
{
    public function test_the_domain_list_uses_the_same_icon_language_as_the_service_page(): void
    {
        app()->setLocale('pl');
        $domain = $this->domain();

        $page = $this->actingAs($this->admin())
            ->get(route('admin.domains.index').'?sort=domain&lang=pl')
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('fa-globe', $page);
        self::assertStringContainsString('fa-filter', $page);
        self::assertStringContainsString('fa-undo', $page);
        self::assertStringContainsString('fa-eye', $page);
        self::assertStringContainsString('fa-trash-alt', $page);
        self::assertStringContainsString('fa-check-circle', $page);
        // The Clients menu sends staff to the full lists, with labels that say so.
        self::assertStringContainsString('Wszystkie usługi', $page);
        self::assertStringContainsString('Wszystkie domeny', $page);
        self::assertStringContainsString('Wszystkie certyfikaty', $page);
        self::assertStringContainsString(route('admin.services.index'), $page);
        self::assertStringContainsString(route('admin.domains.index'), $page);
        foreach (['fa-search', 'fa-file-invoice', 'fa-user-plus', 'fa-envelope'] as $icon) {
            self::assertStringContainsString($icon, $page);
        }
    }

    public function test_the_domain_page_actions_carry_icons(): void
    {
        app()->setLocale('pl');
        $domain = $this->domain();

        $page = $this->actingAs($this->admin())
            ->get(route('admin.domains.show', $domain).'?lang=pl')
            ->assertOk()
            ->getContent();

        self::assertStringContainsString('fa-sync-alt', $page);
        self::assertStringContainsString('fa-calendar-plus', $page);
        // Renew comes before synchronise in the action bar.
        self::assertTrue(strpos($page, 'fa-calendar-plus') < strpos($page, 'fa-sync-alt'));
        self::assertStringContainsString('fa-key', $page);
        self::assertStringContainsString('fa-trash-alt', $page);
        self::assertStringContainsString('fa-globe', $page);
        self::assertStringContainsString('tab=domains', $page);
        // The status badge belongs to the Actions bar, not the page header.
        self::assertTrue(strpos($page, 'fa-cogs') < strpos($page, 'fa-check-circle'));
    }

    private function domain(): Domain
    {
        return Domain::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'status' => 'active',
        ]);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
