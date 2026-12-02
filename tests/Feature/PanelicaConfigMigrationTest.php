<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use Modules\Servers\Panelica\PanelicaModule;
use Tests\TestCase;

final class PanelicaConfigMigrationTest extends TestCase
{
    public function test_panelica_declares_its_tls_switch(): void
    {
        $module = new PanelicaModule;

        self::assertInstanceOf(ModuleConfigProviderInterface::class, $module);
        self::assertSame(['verify_tls'], array_column($module->configSchema('server'), 'name'));
        self::assertSame([], $module->configSchema('product'));
        self::assertSame('none', $module->credentialRequirement()['kind']);
    }

    public function test_the_standard_form_renders_the_declared_switch(): void
    {
        $page = $this->actingAs($this->admin())
            ->get(route('admin.config.servers'))
            ->getContent();

        self::assertStringContainsString('data-module-field="verify_tls"', $page);
        self::assertStringNotContainsString('data-role="pnl-group"', $page);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        ]);
    }
}
