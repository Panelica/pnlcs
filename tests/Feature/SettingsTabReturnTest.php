<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Services\InvoicePdfService;
use Illuminate\Http\UploadedFile;

/*
 * The general settings page is split into tabs. The save posts to a redirect
 * that cannot carry the address fragment, so the active tab travels in a
 * hidden field and the controller returns to it; without the field the page
 * still opens on the first tab.
 */

function settingsTabAdmin(): Admin
{
    return Admin::factory()->create(['role_id' => AdminRole::factory()->create(['name' => 'R'.uniqid(), 'permissions' => ['manage_settings']])->id]);
}

it('returns to the tab the settings were saved from', function () {
    $url = route('admin.settings.general');
    $admin = settingsTabAdmin();

    foreach (['company', 'invoicing', 'domains', 'notifications', 'security', 'automation', 'seo'] as $tab) {
        $this->actingAs($admin, 'admin')
            ->post(route('admin.settings.general.update'), ['settings_tab' => $tab])
            ->assertRedirect($url.'#'.$tab);
    }
});

it('goes back where another screen posted from when there is no tab field', function () {
    $admin = settingsTabAdmin();

    foreach ([null, ''] as $tab) {
        $data = $tab === null ? [] : ['settings_tab' => $tab];
        $this->actingAs($admin, 'admin')
            ->from(route('admin.config.tax'))
            ->post(route('admin.settings.general.update'), $data)
            ->assertRedirect(route('admin.config.tax'));
    }
});

it('lands on the page top for an unknown tab', function () {
    $this->actingAs(settingsTabAdmin(), 'admin')
        ->post(route('admin.settings.general.update'), ['settings_tab' => 'nowhere'])
        ->assertRedirect(route('admin.settings.general'));
});

it('carries the active tab in the settings form and the template forms', function () {
    $view = (string) file_get_contents(resource_path('views/admin/settings/general.blade.php'));

    expect(substr_count($view, '<input type="hidden" name="settings_tab"'))->toBe(3)
        ->and($view)->toContain("document.querySelectorAll('input[name=\"settings_tab\"]')");
});

it('returns invoice template uploads and removals to the invoicing tab', function () {
    $url = route('admin.settings.general');
    $admin = settingsTabAdmin();
    $name = 'PL_invoice_template_v1.77.html';
    $path = dirname(InvoicePdfService::customTemplatePath()).'/'.$name;
    $file = UploadedFile::fake()->createWithContent($name, '<h1>{invoice_number}</h1>');

    $this->actingAs($admin, 'admin')
        ->post(route('admin.settings.invoice-template.upload'), ['template' => $file])
        ->assertRedirect($url.'#invoicing');

    $this->actingAs($admin, 'admin')
        ->delete(route('admin.settings.invoice-template.remove'), ['file' => $name])
        ->assertRedirect($url.'#invoicing');

    expect(is_file($path))->toBeFalse();
});
