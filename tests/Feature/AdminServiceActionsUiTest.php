<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Product;
use App\Models\Service;
use Tests\TestCase;

final class AdminServiceActionsUiTest extends TestCase
{
    public function test_the_status_section_is_named_for_the_service_and_carries_icons(): void
    {
        app()->setLocale('pl');
        $service = $this->service('suspended');

        $page = $this->actingAs($this->admin())
            ->get(route('admin.services.show', $service).'?lang=pl')
            ->assertOk()
            ->getContent();

        self::assertStringNotContainsString('Zarządzanie usługą', $page);
        self::assertStringNotContainsString(__('admin.services.manage_status_hint', ['actions' => __('admin.services.module_actions')]), $page);
        self::assertStringContainsString('Zawieszona', $page);
        self::assertStringContainsString('Usuń', $page);
        self::assertStringContainsString('fa-pause-circle', $page);
        self::assertStringContainsString('fa-trash-alt', $page);
        self::assertStringContainsString('fa-user-plus', $page);
        self::assertStringContainsString('fa-key', $page);
        self::assertStringContainsString('id="service-password"', $page);
        self::assertStringContainsString('fa-magic', $page);
        self::assertStringContainsString('fa-eye', $page);
        self::assertStringContainsString('fa-copy', $page);
        self::assertStringContainsString('serviceGeneratePassword', $page);
        self::assertStringNotContainsString('>Delete<', $page);
        // Field-bearing actions put the button first, the field after it.
        self::assertStringContainsString('title="Zawieś"', $page);
        $create = strpos($page, 'title="Utwórz konto"');
        $unsuspend = strpos($page, 'title="Przywróć"');
        $terminate = strpos($page, 'title="Zakończ"');
        $suspend = strpos($page, 'title="Zawieś"');
        self::assertTrue($create !== false && $unsuspend !== false && $terminate !== false && $suspend !== false);
        self::assertTrue($create < $unsuspend && $unsuspend < $terminate && $terminate < $suspend);
        self::assertTrue($suspend < strpos($page, 'name="reason"'));
        self::assertTrue(strpos($page, 'title="Zmień hasło"') < strpos($page, 'name="password"'));
    }

    public function test_the_header_badge_uses_the_service_status_label(): void
    {
        app()->setLocale('pl');
        $service = $this->service('active');

        $this->actingAs($this->admin())
            ->get(route('admin.services.show', $service).'?lang=pl')
            ->assertOk()
            ->assertSee('Aktywna')
            ->assertSee('fa-check-circle', false);
    }

    private function service(string $status): Service
    {
        $product = Product::factory()->create(['server_type' => 'mailadmin']);

        return Service::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'product_id' => $product->id,
            'status' => $status,
            'username' => null,
            'domain' => 'test.pl',
        ]);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
