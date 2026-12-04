<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Models\Setting;
use App\Models\User;
use App\Services\InvoiceGenerationService;
use Illuminate\Support\Facades\Mail;

/*
 * A client with several stored cards can have each service charged to its own
 * card. services.pay_method_id records the choice; renewals keep services on
 * different cards on different invoices and write the card onto the invoice
 * (invoices.pay_method_id), which the charger reads.
 */

beforeEach(function () {
    Mail::fake();
    Setting::set('AutoChargeEnabled', '1');
});

function spmCard(Client $client, array $attributes = []): PaymentMethod
{
    return PaymentMethod::create($attributes + [
        'client_id' => $client->id,
        'gateway_name' => 'stripe',
        'payment_type' => 'cc',
        'description' => 'Visa',
        'remote_token' => 'pm_'.fake()->unique()->numerify('##########'),
        'gateway_customer_id' => 'cus_'.fake()->unique()->numerify('##########'),
        'last_four' => fake()->numerify('####'),
        'status' => PaymentMethod::STATUS_ACTIVE,
    ]);
}

/** @return array{0: Client, 1: Service, 2: Service, 3: Domain} */
function spmSetup(): array
{
    $client = Client::factory()->create(['tax_exempt' => true]);
    $product = Product::factory()->create(['group_id' => ProductGroup::factory()->create()->id, 'tax' => false]);
    $make = fn ($due) => Service::factory()->create(['client_id' => $client->id, 'product_id' => $product->id, 'status' => 'active',
        'auto_renew' => true, 'billing_cycle' => 'Monthly', 'amount' => 10, 'next_due_date' => $due]);
    $a = $make(now()->addDays(3)->toDateString());
    $b = $make(now()->addDays(4)->toDateString());
    $domain = Domain::factory()->create(['client_id' => $client->id, 'next_due_date' => now()->addDays(5), 'recurring_amount' => 12, 'payment_method' => 'banktransfer']);

    return [$client, $a, $b, $domain];
}

/** "Type#rel_id,..." per invoice, keyed by the invoice's pay_method_id (0 for none). */
function spmInvoices(Client $client): array
{
    return Invoice::where('client_id', $client->id)->orderBy('id')->get()
        ->mapWithKeys(fn ($i) => [(int) $i->pay_method_id => InvoiceItem::where('invoice_id', $i->id)->orderBy('id')->get()
            ->map(fn ($it) => $it->type.'#'.$it->rel_id)->implode(',')])
        ->all();
}

function spmCustomer(Client $client): User
{
    $user = User::factory()->create();
    $user->clients()->attach($client->id);

    return $user;
}

test('without a pinned card the renewal run is unchanged: one invoice, no card on it', function () {
    [$client] = spmSetup();
    spmCard($client);
    spmCard($client);

    app(InvoiceGenerationService::class)->generateDueInvoices();

    expect(Invoice::where('client_id', $client->id)->count())->toBe(1)
        ->and(Invoice::where('client_id', $client->id)->first()->pay_method_id)->toBeNull();
});

test('a service pinned to a card gets its own invoice carrying that card, with its addons', function () {
    [$client, $a, $b, $domain] = spmSetup();
    $card = spmCard($client);
    $a->update(['pay_method_id' => $card->id]);
    $addon = ServiceAddon::create(['service_id' => $a->id, 'client_id' => $client->id, 'status' => 'active', 'amount' => 2, 'billing_cycle' => 'Monthly', 'next_due_date' => now()->addDays(3)]);

    app(InvoiceGenerationService::class)->generateDueInvoices();
    $invoices = spmInvoices($client);

    expect($invoices)->toHaveCount(2)
        ->and($invoices[$card->id])->toBe("Hosting#{$a->id},Addon#{$addon->id}")
        // The other service and the domain stay together on the default card.
        ->and($invoices[0])->toContain("Hosting#{$b->id}")
        ->and($invoices[0])->toContain("Domain#{$domain->id}");

    // Nothing is invoiced twice on the next run.
    app(InvoiceGenerationService::class)->generateDueInvoices();
    expect(Invoice::where('client_id', $client->id)->count())->toBe(2);
});

test('two services on two cards are never put on one invoice', function () {
    [$client, $a, $b] = spmSetup();
    $first = spmCard($client);
    $second = spmCard($client);
    $a->update(['pay_method_id' => $first->id]);
    $b->update(['pay_method_id' => $second->id]);

    app(InvoiceGenerationService::class)->generateDueInvoices();
    $invoices = spmInvoices($client);

    expect($invoices[$first->id])->toBe("Hosting#{$a->id}")
        ->and($invoices[$second->id])->toBe("Hosting#{$b->id}");
});

test('with separate renewal invoices on, the pinned service invoice carries its card', function () {
    Setting::set('InvoiceRenewalsSeparately', '1');
    [$client, $a] = spmSetup();
    $card = spmCard($client);
    $a->update(['pay_method_id' => $card->id]);

    app(InvoiceGenerationService::class)->generateDueInvoices();

    expect(spmInvoices($client)[$card->id])->toBe("Hosting#{$a->id}")
        ->and(Invoice::where('client_id', $client->id)->whereNotNull('pay_method_id')->count())->toBe(1);
});

test('the customer picks a card for a service, and an open invoice for only that service follows', function () {
    [$client, $a, $b] = spmSetup();
    spmCard($client);
    $card = spmCard($client);
    app(InvoiceGenerationService::class)->generateDueInvoices();
    $mixed = Invoice::where('client_id', $client->id)->first();

    $own = Invoice::factory()->create(['client_id' => $client->id, 'status' => 'unpaid']);
    InvoiceItem::create(['invoice_id' => $own->id, 'type' => 'Hosting', 'rel_id' => $a->id, 'description' => 'x', 'amount' => 10]);

    $this->actingAs(spmCustomer($client))
        ->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id])
        ->assertSessionHas('success');

    expect($a->fresh()->pay_method_id)->toBe($card->id)
        ->and($own->fresh()->pay_method_id)->toBe($card->id)
        // That invoice also carries the other service and the domain: the
        // choice was made for one service, not for the rest of it.
        ->and($mixed->fresh()->pay_method_id)->toBeNull();

    // And back to the default.
    $this->actingAs(spmCustomer($client))->post(route('client.services.pay-method', $a), ['pay_method_id' => '']);
    expect($a->fresh()->pay_method_id)->toBeNull()->and($own->fresh()->pay_method_id)->toBeNull();
});

test('a card that is not the client\'s own stored card cannot be picked', function () {
    [$client, $a] = spmSetup();
    spmCard($client);
    $other = spmCard(Client::factory()->create());
    $bankReference = PaymentMethod::create(['client_id' => $client->id, 'payment_type' => 'BankAccount', 'description' => 'Bank', 'last_four' => '1234']);
    $needsUpdate = spmCard($client, ['status' => PaymentMethod::STATUS_REQUIRES_UPDATE]);
    $user = spmCustomer($client);

    foreach ([$other, $bankReference, $needsUpdate] as $card) {
        $this->actingAs($user)->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id])
            ->assertSessionHas('error', __('client.services.pay_method_invalid'));
    }

    expect($a->fresh()->pay_method_id)->toBeNull();
});

test('another client\'s service cannot be changed', function () {
    [$client, $a] = spmSetup();
    $stranger = Client::factory()->create();
    $card = spmCard($stranger);

    $this->actingAs(spmCustomer($stranger))->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id])->assertForbidden();
});

test('staff signed in as the customer cannot pick the card', function () {
    [$client, $a] = spmSetup();
    $card = spmCard($client);

    $this->actingAs(spmCustomer($client))->withSession(['impersonating_admin_id' => 1, 'impersonating_admin_name' => 'Staff'])
        ->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id])
        ->assertSessionHas('error', __('client.payment_methods.staff_cannot_consent'));

    expect($a->fresh()->pay_method_id)->toBeNull();
});

test('the choice is offered on the service page only when there is one to make', function () {
    [$client, $a] = spmSetup();
    $first = spmCard($client);
    $user = spmCustomer($client);
    $form = 'action="'.route('client.services.pay-method', $a).'"';

    expect($this->actingAs($user)->get(route('client.services.show', $a))->assertOk()->getContent())->not->toContain($form);

    $second = spmCard($client);
    $page = $this->actingAs($user)->get(route('client.services.show', $a))->assertOk()->getContent();
    expect($page)->toContain($form)->and($page)->toContain(e($second->label()));

    Setting::set('AutoChargeEnabled', '0');
    expect($this->actingAs($user)->get(route('client.services.show', $a))->getContent())->not->toContain($form);
});

test('removing a card sends its services back to the default card and leaves raised invoices alone', function () {
    [$client, $a] = spmSetup();
    $card = spmCard($client);
    spmCard($client);
    $a->update(['pay_method_id' => $card->id]);
    $invoice = Invoice::factory()->create(['client_id' => $client->id, 'status' => 'unpaid', 'pay_method_id' => $card->id]);

    $this->actingAs(spmCustomer($client))->delete(route('client.payment-methods.destroy', $card));

    expect($a->fresh()->pay_method_id)->toBeNull()
        // AutoChargeService::cardFor never swaps a named card for another one.
        ->and($invoice->fresh()->pay_method_id)->toBe($card->id);
});

test('staff set the card on the service form, and a form without the field leaves it alone', function () {
    [$client, $a] = spmSetup();
    $card = spmCard($client);
    $foreign = spmCard(Client::factory()->create());
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);
    $form = fn (array $extra = []) => $extra + ['product_id' => $a->product_id, 'domain' => $a->domain, 'username' => $a->username,
        'billing_cycle' => $a->billing_cycle, 'amount' => $a->amount, 'override_auto_suspend_date' => null, 'notes' => null];

    $this->actingAs($admin, 'admin')->get(route('admin.services.show', $a))->assertOk()->assertSee('name="pay_method_id"', false);

    $this->actingAs($admin, 'admin')->put(route('admin.services.update', $a), $form(['pay_method_id' => $card->id]))->assertSessionHasNoErrors();
    expect($a->fresh()->pay_method_id)->toBe($card->id);

    $this->actingAs($admin, 'admin')->put(route('admin.services.update', $a), $form())->assertSessionHasNoErrors();
    expect($a->fresh()->pay_method_id)->toBe($card->id);

    $this->actingAs($admin, 'admin')->put(route('admin.services.update', $a), $form(['pay_method_id' => $foreign->id]))->assertSessionHasErrors('pay_method_id');
    expect($a->fresh()->pay_method_id)->toBe($card->id);
});

test('a login without the invoices permission cannot pick the card', function () {
    [$client, $a] = spmSetup();
    $card = spmCard($client);
    spmCard($client);
    $services = User::factory()->create();
    $client->users()->attach($services->id, ['owner' => false, 'permissions' => json_encode(['products', 'manageproducts'])]);
    $billing = User::factory()->create();
    $client->users()->attach($billing->id, ['owner' => false, 'permissions' => json_encode(['products', 'invoices'])]);
    $form = 'action="'.route('client.services.pay-method', $a).'"';

    expect($this->actingAs($services)->get(route('client.services.show', $a))->assertOk()->getContent())->not->toContain($form);
    $this->actingAs($services)->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id])->assertForbidden();
    expect($a->fresh()->pay_method_id)->toBeNull();

    expect($this->actingAs($billing)->get(route('client.services.show', $a))->assertOk()->getContent())->toContain($form);
    $this->actingAs($billing)->post(route('client.services.pay-method', $a), ['pay_method_id' => $card->id]);
    expect($a->fresh()->pay_method_id)->toBe($card->id);
});
