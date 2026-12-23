<?php

use App\Mail\CreditNoteMail;
use App\Mail\InvoiceCreatedMail;
use App\Mail\ServiceWelcomeMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\InvoicePdfService;

/*
 * Two places an addon can now change without touching core:
 *
 * - The PDF's file name comes from InvoicePdfService::filename(), for the
 *   download and every mail attachment alike, so an addon that binds its own
 *   InvoicePdfService names its documents everywhere at once.
 * - ServiceHostingFeatures lets an addon narrow the hosting tools a service
 *   offers; a hidden tool is refused by its page too, not only left off the
 *   menu.
 */

function hookedHostingService(): array
{
    $server = Server::create([
        'name' => 'Panel', 'hostname' => 'panel.test', 'ip_address' => '10.0.0.4',
        'type' => 'panelica', 'username' => 'u', 'password' => 'pk', 'access_hash' => 'sk',
        'port' => 8443, 'active' => true,
    ]);
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->clients()->attach($client->id);
    $product = Product::factory()->create(['server_type' => 'panelica']);
    $service = Service::factory()->create([
        'client_id' => $client->id, 'product_id' => $product->id, 'server_id' => $server->id,
        'status' => 'active', 'module_data' => ['panelica_user_id' => 'acct-1'],
    ]);

    return [$user, $service];
}

test('the file name carries the number, with the separators a file name cannot hold replaced', function () {
    $invoice = Invoice::factory()->create(['invoice_num' => 'INV/2026\\0042']);
    $pdf = app(InvoicePdfService::class);

    expect($pdf->filename($invoice))->toBe('invoice-INV-2026-0042.pdf')
        ->and($pdf->filename($invoice, 'credit-note'))->toBe('credit-note-INV-2026-0042.pdf');
});

test('an invoice without a number is named by its id', function () {
    // A draft has no number yet.
    $invoice = (new Invoice)->forceFill(['id' => 77, 'invoice_num' => null]);

    expect(app(InvoicePdfService::class)->filename($invoice))->toBe('invoice-77.pdf');
});

test('the mail attachments keep the names they had', function () {
    $invoice = Invoice::factory()->create(['invoice_num' => 'INV-000042']);
    $creditNote = Invoice::factory()->create(['invoice_num' => 'CN-000007', 'source_invoice_id' => $invoice->id]);

    expect((new InvoiceCreatedMail($invoice))->attachments()[0]->as)->toBe('invoice-INV-000042.pdf')
        ->and((new CreditNoteMail($creditNote))->attachments()[0]->as)->toBe('credit-note-CN-000007.pdf');
});

test('an addon that binds its own PDF service names the download and the attachments', function () {
    app()->bind(InvoicePdfService::class, fn () => new class extends InvoicePdfService
    {
        public function filename(Invoice $invoice, string $prefix = 'invoice'): string
        {
            return 'faktura-'.$invoice->invoice_num.'.pdf';
        }
    });
    $invoice = Invoice::factory()->create(['invoice_num' => '1000000042']);

    expect((new InvoiceCreatedMail($invoice))->attachments()[0]->as)->toBe('faktura-1000000042.pdf')
        ->and(app(InvoicePdfService::class)->download($invoice)->headers->get('content-disposition'))
        ->toContain('faktura-1000000042.pdf');
});

test('without a hook the service offers what its module offers', function () {
    [, $service] = hookedHostingService();

    expect($service->hostingFeatureKeys())->toContain('ftp')->toContain('dns');
});

test('a hook that returns a list keeps only those tools the module offers', function () {
    [, $service] = hookedHostingService();
    add_hook('ServiceHostingFeatures', 10, fn (array $vars) => ['ftp', 'not-a-tool']);

    expect($service->hostingFeatureKeys())->toBe(['ftp']);
});

test('a hook that returns nothing leaves the list alone, and the hook is told the list', function () {
    [, $service] = hookedHostingService();
    $seen = null;
    add_hook('ServiceHostingFeatures', 10, function (array $vars) use (&$seen) {
        $seen = $vars;
    });

    $keys = $service->hostingFeatureKeys();

    expect($keys)->toContain('ftp')
        ->and($seen['service']->id)->toBe($service->id)
        ->and($seen['features'])->toBe($keys);
});

test('a hidden tool is refused by its page, not only left off the menu', function () {
    [$user, $service] = hookedHostingService();
    add_hook('ServiceHostingFeatures', 10, fn () => ['dns']);

    $this->actingAs($user)->get(route('client.services.ftp', $service))
        ->assertRedirect(route('client.services.show', $service));
});

test('the welcome mail gives no mail settings when the mailboxes are hidden', function () {
    [, $service] = hookedHostingService();
    $mailHost = fn () => (new ServiceWelcomeMail($service))->content()->with['mailHost'];

    expect($mailHost())->not->toBeNull();

    add_hook('ServiceHostingFeatures', 10, fn () => ['ftp']);

    expect($mailHost())->toBeNull();
});
