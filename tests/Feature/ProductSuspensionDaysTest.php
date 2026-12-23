<?php

use App\Events\ServiceSuspended;
use App\Mail\ServiceSuspensionMail;
use App\Mail\ServiceTerminationNoticeMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Language;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Setting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
 * A product may keep its own suspension and termination days.
 *
 * Both were general settings only (AutoSuspensionDays, AutoTermination*), so
 * a product that wants a longer grace - a website a small business depends
 * on, a service whose data is kept after it ends - changed it for every
 * hosting account too. Empty, the general settings apply as before.
 */
function daysProduct(array $attrs = []): Product
{
    return Product::factory()->create(array_merge([
        'group_id' => ProductGroup::factory()->create()->id, 'type' => 'other', 'server_type' => null,
    ], $attrs));
}

/** A module-less service whose client owes an invoice $overdue days past due. */
function daysService(Product $product, int $overdue, array $attrs = []): Service
{
    $client = Client::factory()->create();
    $service = Service::factory()->create(array_merge([
        'client_id' => $client->id, 'product_id' => $product->id, 'server_id' => null,
        'status' => 'active', 'domain' => 'svc-'.uniqid().'.test',
    ], $attrs));

    $invoice = Invoice::factory()->create(['client_id' => $client->id, 'status' => 'overdue', 'due_date' => now()->subDays($overdue), 'total' => 20]);
    InvoiceItem::create(['invoice_id' => $invoice->id, 'client_id' => $client->id, 'type' => 'Hosting', 'rel_id' => $service->id,
        'description' => 'x', 'amount' => 20, 'taxed' => false, 'due_date' => now()->subDays($overdue)]);

    return $service;
}

test('a product with a longer grace is not suspended on the general one', function () {
    Setting::set('AutoSuspensionDays', '3');
    $own = daysService(daysProduct(['suspend_after_days' => 14]), 5);
    $general = daysService(daysProduct(), 5);

    $this->artisan('pnlcs:auto-suspend')->assertSuccessful();

    expect($own->fresh()->status)->toBe('active')
        ->and($general->fresh()->status)->toBe('suspended');
});

test('it is suspended once its own grace has passed', function () {
    Setting::set('AutoSuspensionDays', '3');
    $own = daysService(daysProduct(['suspend_after_days' => 14]), 15);

    $this->artisan('pnlcs:auto-suspend')->assertSuccessful();

    expect($own->fresh()->status)->toBe('suspended');
});

test('a product with a shorter grace is suspended before the general one', function () {
    Setting::set('AutoSuspensionDays', '3');
    $own = daysService(daysProduct(['suspend_after_days' => 1]), 2);

    $this->artisan('pnlcs:auto-suspend')->assertSuccessful();

    expect($own->fresh()->status)->toBe('suspended');
});

test('a product with its own termination days is terminated even while the general switch is off', function () {
    Setting::set('AutoTerminationEnabled', '0');
    $product = daysProduct(['terminate_after_days' => 90]);
    $suspended = ['status' => 'suspended', 'suspension_reason' => 'Overdue Invoice - Automatic Suspension'];
    $old = daysService($product, 120, $suspended + ['suspension_date' => now()->subDays(100)]);
    $recent = daysService($product, 60, $suspended + ['suspension_date' => now()->subDays(45)]);
    $other = daysService(daysProduct(), 120, $suspended + ['suspension_date' => now()->subDays(100)]);

    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();

    expect($old->fresh()->status)->toBe('terminated')
        ->and($recent->fresh()->status)->toBe('suspended')
        // Without its own days, the general switch (off) decides.
        ->and($other->fresh()->status)->toBe('suspended');
});

test('a product with longer termination days outlasts the general ones', function () {
    Setting::set('AutoTerminationEnabled', '1');
    Setting::set('AutoTerminationDays', '30');
    $suspended = ['status' => 'suspended', 'suspension_reason' => 'Overdue Invoice - Automatic Suspension', 'suspension_date' => now()->subDays(45)];
    $own = daysService(daysProduct(['terminate_after_days' => 90]), 60, $suspended);
    $general = daysService(daysProduct(), 60, $suspended);

    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();

    expect($own->fresh()->status)->toBe('suspended')
        ->and($general->fresh()->status)->toBe('terminated');
});

test('a product with -1 is never auto-suspended and sends no suspension mail', function () {
    Mail::fake();
    Event::fake([ServiceSuspended::class]);
    Setting::set('AutoSuspensionDays', '3');
    $service = daysService(daysProduct(['suspend_after_days' => -1]), 100);

    $this->artisan('pnlcs:auto-suspend')->assertSuccessful();

    expect($service->fresh()->status)->toBe('active');
    Event::assertNotDispatched(ServiceSuspended::class);
    Mail::assertNotQueued(ServiceSuspensionMail::class);
});

test('the product form saves the days, and empty goes back to the general settings', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
    $product = daysProduct(['pay_type' => 'recurring']);
    $form = fn (array $extra) => array_merge([
        'name' => $product->name, 'group_id' => $product->group_id, 'type' => 'other', 'pay_type' => 'recurring',
    ], $extra);

    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), $form(['suspend_after_days' => '14', 'terminate_after_days' => '90', 'terminate_notice_days' => '7']))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->suspend_after_days)->toBe(14)->and($product->fresh()->terminate_after_days)->toBe(90)
        ->and($product->fresh()->terminate_notice_days)->toBe(7);

    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), $form(['suspend_after_days' => '', 'terminate_after_days' => '']))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->suspend_after_days)->toBeNull()->and($product->fresh()->terminate_after_days)->toBeNull();

    $this->actingAs($admin, 'admin')->get(route('admin.products.edit', $product))->assertOk()
        ->assertSee(__('admin.products.suspend_after_days'));
});

test('the product form saves -1 as never suspend and shows the hint', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
    $product = daysProduct(['pay_type' => 'recurring']);

    $this->actingAs($admin, 'admin')->put(route('admin.products.update', $product), [
        'name' => $product->name,
        'group_id' => $product->group_id,
        'type' => 'other',
        'pay_type' => 'recurring',
        'suspend_after_days' => '-1',
    ])->assertSessionHasNoErrors();

    expect($product->fresh()->suspend_after_days)->toBe(-1);

    $this->actingAs($admin, 'admin')->get(route('admin.products.edit', $product))
        ->assertOk()
        ->assertSee(e(__('admin.products.suspend_after_days_never_hint')), false);
});

/*
 * A product with notice days: the customer is emailed the date the service
 * ends that many days ahead, and it ends on that date, not before.
 */
test('a product with notice days tells the customer the date first, and terminates on it', function () {
    Mail::fake();
    $product = daysProduct(['terminate_after_days' => 30, 'terminate_notice_days' => 7]);
    $suspended = ['status' => 'suspended', 'suspension_reason' => 'Overdue Invoice - Automatic Suspension'];
    $early = daysService($product, 50, $suspended + ['suspension_date' => now()->subDays(20)]);
    $service = daysService($product, 53, $suspended + ['suspension_date' => now()->subDays(23)]);
    // Suspended long ago and never told: the date is still 7 days from the notice.
    $late = daysService($product, 90, $suspended + ['suspension_date' => now()->subDays(60)]);

    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();
    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();

    expect($early->fresh())->status->toBe('suspended')->termination_notice_date->toBeNull()
        ->and($service->fresh())->status->toBe('suspended')
        ->and($service->fresh()->termination_notice_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($late->fresh())->status->toBe('suspended')
        ->and($late->fresh()->termination_notice_date->toDateString())->toBe(now()->addDays(7)->toDateString());
    Mail::assertQueued(ServiceTerminationNoticeMail::class, 2);
    Mail::assertQueued(ServiceTerminationNoticeMail::class, fn ($mail) => $mail->service->is($service) && $mail->endsOn->isSameDay(now()->addDays(7)));

    $this->travel(6)->days();
    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();
    expect($service->fresh()->status)->toBe('suspended');

    $this->travel(1)->days();
    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();
    expect($service->fresh()->status)->toBe('terminated')
        ->and($late->fresh()->status)->toBe('terminated')
        // Its turn has come meanwhile: told now, not terminated.
        ->and($early->fresh()->status)->toBe('suspended');
    Mail::assertQueued(ServiceTerminationNoticeMail::class, 3);
});

test('a notice from an earlier suspension does not count, and no address means no termination', function () {
    Mail::fake();
    $product = daysProduct(['terminate_after_days' => 30, 'terminate_notice_days' => 7]);
    $suspended = ['status' => 'suspended', 'suspension_reason' => 'Overdue Invoice - Automatic Suspension', 'suspension_date' => now()->subDays(40)];
    $again = daysService($product, 80, $suspended + ['termination_notice_sent_at' => now()->subDays(90), 'termination_notice_date' => now()->subDays(83)]);
    $silent = daysService($product, 80, $suspended);
    $silent->client->update(['email' => '']);

    $this->artisan('pnlcs:auto-terminate')->assertSuccessful();

    expect($again->fresh())->status->toBe('suspended')
        ->and($again->fresh()->termination_notice_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($silent->fresh())->status->toBe('suspended')->termination_notice_date->toBeNull();
    Mail::assertQueued(ServiceTerminationNoticeMail::class, 1);
});

test('the notice gives the date in the customer\'s language', function () {
    $service = daysService(daysProduct(['name' => 'Backup 100']), 50);
    // Switched on: an email takes the language the site shows the customer.
    Language::updateOrCreate(['code' => 'it'], ['name' => 'it', 'native_name' => 'it', 'is_active' => true]);
    $service->client->update(['language' => 'it']);
    $mail = new ServiceTerminationNoticeMail($service->fresh(), now()->addDays(7));

    $mail->assertHasSubject(__('email.service_termination_notice.subject', ['product' => 'Backup 100', 'date' => now()->addDays(7)->format(date_fmt())], 'it'));
    $mail->assertSeeInHtml(__('email.service_termination_notice.ends_on', ['date' => now()->addDays(7)->format(date_fmt())], 'it'));
});
