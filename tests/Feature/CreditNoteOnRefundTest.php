<?php

use App\Mail\CreditNoteMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\Language;
use App\Models\Setting;
use App\Services\EmailTemplateService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Mail;

/*
 * Money given back on an issued invoice needs its fiscal document: a credit
 * note against that invoice. A refund used to move the money and leave the
 * invoice standing alone, with nothing to justify the payment going out.
 */

/** A paid VAT invoice of two lines at 22%: 100 + 2 x 50, 244 with VAT. */
function cnPaidInvoice(): Invoice
{
    Setting::set('CreditNoteOnRefund', '1');
    Setting::set('InvoiceNumberFormat', 'PNL-{num:1}');
    $client = Client::factory()->create(['tax_exempt' => false, 'credit' => 0]);
    $invoice = app(InvoiceService::class)->createInvoice($client, [
        ['type' => 'Hosting', 'rel_id' => 7, 'description' => 'Backup 100', 'amount' => 100, 'tax_rate' => 22],
        ['type' => 'Item', 'description' => 'Extra accounts', 'amount' => 50, 'qty' => 2, 'tax_rate' => 22],
    ], ['type' => 'vat', 'tax_mode' => null]);
    app(PaymentService::class)->applyPayment($invoice, 'banktransfer', 'tx-'.$invoice->id, (float) $invoice->total);

    return $invoice->fresh();
}

test('a full refund issues a credit note with the invoice\'s lines in the negative', function () {
    $invoice = cnPaidInvoice();
    expect((float) $invoice->total)->toBe(244.0);

    $result = app(PaymentService::class)->refundInvoice($invoice, null, ['gateway_refund' => false, 'reason' => 'Order refused']);
    $note = $invoice->creditNotes()->sole();

    expect($result['success'])->toBeTrue()
        ->and($result['credit_note']->is($note))->toBeTrue()
        ->and($result['message'])->toContain($note->invoice_num)
        ->and($note->isCreditNote())->toBeTrue()
        ->and($note->documentKind())->toBe('credit_note')
        ->and($note->creditedInvoice->is($invoice))->toBeTrue()
        ->and($note->invoice_num)->toBe('PNL-'.((int) substr($invoice->invoice_num, 4) + 1))
        ->and($note->status)->toBe('paid')
        ->and($note->type)->toBe('vat')
        ->and([(float) $note->subtotal, (float) $note->tax, (float) $note->total])->toBe([-200.0, -44.0, -244.0])
        ->and($note->items->map(fn ($item) => [$item->type, (float) $item->amount, $item->qty, (float) $item->tax_rate])->all())
        ->toBe([['CreditNote', -100.0, 1, 22.0], ['CreditNote', -50.0, 2, 22.0]])
        ->and($note->notes)->toContain($invoice->invoice_num)->toContain('Order refused')
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('a partial refund credits that part, and the credit notes never exceed the invoice', function () {
    $invoice = cnPaidInvoice();
    $payments = app(PaymentService::class);

    $payments->refundInvoice($invoice, 122.0, ['gateway_refund' => false]);
    $first = $invoice->creditNotes()->sole();
    expect([(float) $first->subtotal, (float) $first->tax, (float) $first->total])->toBe([-100.0, -22.0, -122.0])
        ->and($first->items->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-50.0, -25.0]);

    $payments->refundInvoice($invoice->fresh(), 122.0, ['gateway_refund' => false]);
    expect($invoice->creditNotes()->count())->toBe(2)
        ->and((float) $invoice->creditNotes()->sum('total'))->toBe(-244.0)
        ->and(app(InvoiceService::class)->createCreditNote($invoice->fresh(), 10.0))->toBeNull();
});

test('with the setting off a refund issues no credit note', function () {
    $invoice = cnPaidInvoice();
    Setting::set('CreditNoteOnRefund', '0');

    $result = app(PaymentService::class)->refundInvoice($invoice, null, ['gateway_refund' => false]);

    expect($result['success'])->toBeTrue()
        ->and($result['credit_note'])->toBeNull()
        ->and($invoice->creditNotes()->exists())->toBeFalse()
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('a refund on a proforma credits the VAT invoice issued from it', function () {
    $client = Client::factory()->create();
    $proforma = Invoice::factory()->create(['client_id' => $client->id, 'type' => 'proforma', 'status' => 'paid', 'total' => 50, 'invoice_num' => 'PRO-1']);
    $vat = Invoice::factory()->create(['client_id' => $client->id, 'type' => 'vat', 'status' => 'paid', 'total' => 50, 'subtotal' => 50, 'tax' => 0, 'invoice_num' => '7/PNL', 'source_invoice_id' => $proforma->id]);

    $note = app(InvoiceService::class)->createCreditNote($proforma, 50.0);

    expect($note)->not->toBeNull()
        ->and($note->creditedInvoice->is($vat))->toBeTrue()
        ->and((float) $note->total)->toBe(-50.0);
});

test('no credit note for a proforma that never became a VAT invoice, nor for a credit note', function () {
    $invoices = app(InvoiceService::class);
    $client = Client::factory()->create();
    $proforma = Invoice::factory()->create(['client_id' => $client->id, 'type' => 'proforma', 'status' => 'paid', 'total' => 50, 'invoice_num' => 'PRO-1']);

    expect($invoices->createCreditNote($proforma, 50.0))->toBeNull();

    $note = $invoices->createCreditNote(cnPaidInvoice(), 244.0);
    expect($invoices->createCreditNote($note, 10.0))->toBeNull();
});

test('the customer is emailed the credit note as a PDF, in their language', function () {
    Mail::fake();
    // Switched on: an email takes the language the site shows the customer.
    Language::updateOrCreate(['code' => 'de'], ['name' => 'de', 'native_name' => 'de', 'is_active' => true]);
    $invoice = cnPaidInvoice();
    $invoice->client->update(['country' => 'DE', 'language' => 'de']);

    $note = app(InvoiceService::class)->createCreditNote($invoice->fresh(), 244.0);

    Mail::assertQueued(CreditNoteMail::class, fn ($mail) => $mail->creditNote->is($note) && $mail->hasTo($invoice->client->billingEmail()));

    $mail = new CreditNoteMail($note);
    $mail->assertHasSubject(__('email.credit_note.subject', ['number' => $note->invoice_num], 'de'));
    $mail->assertSeeInHtml($invoice->invoice_num);
    expect($mail->attachments())->toHaveCount(1);
});

test('the credit note email binds to its template and fills both document numbers', function () {
    $note = app(InvoiceService::class)->createCreditNote(cnPaidInvoice(), 244.0);
    $templates = app(EmailTemplateService::class);

    expect(EmailTemplate::where('name', 'Credit Note')->where('language', 'en')->exists())->toBeTrue()
        ->and($templates->forMailable(CreditNoteMail::class)?->name)->toBe('Credit Note');

    $vars = $templates->varsFor(['creditNote' => $note, 'invoice' => $note->creditedInvoice]);

    expect($vars['credit_note_num'])->toBe($note->invoice_num)
        ->and($vars['credit_note_total'])->toBe('244.00')
        ->and($vars['invoice_num'])->toBe($note->creditedInvoice->invoice_num)
        ->and($vars['invoice_date'])->not->toBe('');
});

test('the admin pages head a credit note as one and link it with its invoice', function () {
    $invoice = cnPaidInvoice();
    $note = app(InvoiceService::class)->createCreditNote($invoice, 244.0);
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.show', $note))
        ->assertOk()
        ->assertSee(__('admin.search.credit_note_title', ['num' => $note->invoice_num]))
        ->assertSee(route('admin.invoices.show', $invoice));

    $this->actingAs($admin, 'admin')->get(route('admin.invoices.show', $invoice))
        ->assertOk()
        ->assertSee(route('admin.invoices.show', $note));
});

test('the setting is saved from General Settings and shown in the form', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['CreditNoteOnRefund' => '1'])->assertSessionHasNoErrors();
    expect(Setting::get('CreditNoteOnRefund'))->toBe('1');

    $this->actingAs($admin, 'admin')->get(route('admin.settings.general'))->assertOk()
        ->assertSee('name="CreditNoteOnRefund"', false)
        ->assertSee(__('admin.settings.credit_note_on_refund'));
});
