<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Setting;
use App\Providers\AddonServiceProvider;
use App\Services\AddonManager;
use Illuminate\Http\UploadedFile;
use Modules\Addons\BankPayments\Models\BankMailbox;
use Modules\Addons\BankPayments\Models\BankMatch;
use Modules\Addons\BankPayments\Models\BankMessage;
use Modules\Addons\BankPayments\Models\BankPayerProfile;
use Modules\Addons\BankPayments\Models\BankTransaction;
use Modules\Addons\BankPayments\Services\InvoiceMatcher;

beforeEach(fn () => ensureBankPaymentsTables());

function bankAssignmentBoot(): void
{
    Setting::set('addon_bank_payments_active', '1', 'addons');
    app()->forgetInstance(AddonManager::class);
    (new AddonServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
}

function bankAssignmentTransaction(string $sender = 'MOONSTONE MAGDALENA NOWARA', float $amount = 172.20): BankTransaction
{
    $mailbox = BankMailbox::create([
        'name' => 'Assignment '.uniqid(),
        'host' => 'imap.example.test',
        'port' => 993,
        'encryption' => 'ssl',
        'username' => 'bank@example.test',
        'password' => 'secret',
        'folder' => 'INBOX',
        'bank' => 'nest_bank',
        'parser' => 'nest_bank',
        'active' => true,
        'validate_cert' => true,
    ]);

    $message = BankMessage::create([
        'bank_mailbox_id' => $mailbox->id,
        'uid' => random_int(1, 1000000),
        'uidvalidity' => 1,
        'subject' => 'Wpływ na konto',
        'content_hash' => hash('sha256', uniqid('', true)),
        'status' => 'parsed',
    ]);

    return BankTransaction::create([
        'bank_message_id' => $message->id,
        'bank' => 'nest_bank',
        'operation_type' => 'Wpływ na konto',
        'transaction_date' => '2026-11-27',
        'amount' => $amount,
        'currency' => 'PLN',
        'sender_name' => $sender,
        'reference' => 'Proforma',
        'fingerprint' => hash('sha256', uniqid('', true)),
        'matching_status' => 'unmatched',
    ]);
}

function bankAssignmentInvoice(): array
{
    $client = Client::factory()->create(['company_name' => 'MOONSTONE MAGDALENA NOWARA']);
    $invoice = Invoice::factory()->create([
        'client_id' => $client->id,
        'invoice_num' => 'PRO-NAWARA-'.uniqid(),
        'total' => 172.20,
        'status' => 'unpaid',
        'due_date' => now()->addDays(14),
    ]);

    return [$client, $invoice];
}

it('lets an operator assign an unmatched transfer to an invoice', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');
    [$client, $invoice] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    $this->get(route('admin.bank-payments.transactions.assign', $transaction))
        ->assertOk()
        ->assertSee($client->company_name);

    $this->post(route('admin.bank-payments.transactions.assign.store', $transaction), [
        'invoice_id' => $invoice->id,
    ])->assertSessionHas('success');

    $match = BankMatch::where('bank_transaction_id', $transaction->id)->firstOrFail();

    expect($match->invoice_id)->toBe($invoice->id)
        ->and((float) $match->amount)->toBe(172.20)
        ->and($match->criteria['manual'])->toBeTrue()
        ->and($transaction->fresh()->matching_status)->toBe('review')
        ->and($invoice->fresh()->status)->toBe('unpaid');
});

it('learns a payer after a manual booking and can forget it', function () {
    bankAssignmentBoot();
    AddonSetting::setSetting('bank_payments', 'mode', 'semi_auto');
    $this->actingAs(Admin::factory()->create(), 'admin');
    [, $invoice] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    $this->post(route('admin.bank-payments.transactions.assign.store', $transaction), [
        'invoice_id' => $invoice->id,
        'amount' => 172.20,
    ])->assertSessionHas('success');

    $match = BankMatch::where('bank_transaction_id', $transaction->id)->firstOrFail();

    $this->post(route('admin.bank-payments.matches.approve', $match))
        ->assertSessionHas('success');

    $profile = BankPayerProfile::where('client_id', $invoice->client_id)->firstOrFail();

    expect($profile->sender_name_normalized)->toBe('moonstone magdalena nowara')
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and($transaction->fresh()->matching_status)->toBe('imported');

    $this->get(route('admin.bank-payments.payers.index'))
        ->assertOk()
        ->assertSee($profile->sender_name);

    $this->delete(route('admin.bank-payments.payers.destroy', $profile))
        ->assertSessionHas('success');

    expect(BankPayerProfile::find($profile->id))->toBeNull();
});

it('recalculates an existing unmatched transaction', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');
    [, $invoice] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    $this->artisan('pnlcs:bank-payments:rematch', ['--transaction' => $transaction->id])
        ->assertSuccessful();

    expect(BankMatch::where('bank_transaction_id', $transaction->id)->firstOrFail()->invoice_id)
        ->toBe($invoice->id)
        ->and($transaction->fresh()->matching_status)->toBe('review');

    $this->get(route('admin.bank-payments.matches.index'))
        ->assertOk()
        ->assertSee('56%');
});

it('uses a learned payer to propose a future invoice for the same client', function () {
    bankAssignmentBoot();
    AddonSetting::setSetting('bank_payments', 'mode', 'semi_auto');
    $this->actingAs(Admin::factory()->create(), 'admin');
    [$client, $invoice] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    $this->post(route('admin.bank-payments.transactions.assign.store', $transaction), [
        'invoice_id' => $invoice->id,
        'amount' => 172.20,
    ]);
    $this->post(route('admin.bank-payments.matches.approve', BankMatch::where('bank_transaction_id', $transaction->id)->firstOrFail()));

    $client->update(['company_name' => 'A new trading name']);

    $next = Invoice::factory()->create([
        'client_id' => $client->id,
        'invoice_num' => 'PRO-NAWARA-'.uniqid(),
        'total' => 88.00,
        'status' => 'unpaid',
        'due_date' => now()->addDays(14),
    ]);
    $nextTransaction = bankAssignmentTransaction('Moonstone Magdalena Nowara', 88.00);

    $result = app(InvoiceMatcher::class)->match($nextTransaction);
    $match = BankMatch::where('bank_transaction_id', $nextTransaction->id)->firstOrFail();

    expect($result['status'])->toBe('review')
        ->and($match->invoice_id)->toBe($next->id)
        ->and($match->criteria['learned_match'])->toBeTrue()
        ->and($match->criteria['client_match'])->toBeTrue();
});


it('imports Nest Bank operation CSV and skips duplicates on a second import', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->get(route('admin.bank-payments.index'))
        ->assertOk()
        ->assertSee(__('bank-payments::dashboard.import_csv'))
        ->assertSee('csv-import-row', false);

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transactions = BankTransaction::where('source', 'csv')->orderBy('id')->get();

    expect($transactions)->toHaveCount(2)
        ->and($transactions[0]->bank_message_id)->toBeNull()
        ->and($transactions[0]->verified_at)->not->toBeNull()
        ->and($transactions[0]->verification_source)->toBe('csv')
        ->and($transactions[0]->verificationLabel())->toBe(__('bank-payments::matches.verified_csv'))
        ->and((float) $transactions[0]->amount)->toBe(1314.87)
        ->and($transactions[1]->transaction_date?->toDateString())->toBe('2026-11-02')
        ->and((float) $transactions[1]->amount)->toBe(553.5)
        ->and($transactions[1]->reference)->toBe('R2026/10/NR-157')
        ->and($transactions[1]->raw_payload['split_payment'])->toBeTrue()
        ->and($transactions[1]->raw_payload['vat_amount'])->toBe(103.5);

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('info');

    expect(BankTransaction::where('source', 'csv')->count())->toBe(2)
        ->and(AddonSetting::getSetting('bank_payments', 'csv_default_bank'))->toBe('nest_bank');
});


it('verification-only import confirms an email transfer without creating a CSV transaction', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $email = bankAssignmentTransaction('EXAMPLE BUYER', 1314.87);
    $email->update([
        'reference' => 'PRO-2026/11-000005',
        'transaction_date' => '2026-11-27',
        'currency' => 'PLN',
    ]);

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'verify_only' => '1',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $email->refresh();

    expect(BankTransaction::where('source', 'csv')->count())->toBe(0)
        ->and($email->verified_at)->not->toBeNull()
        ->and($email->verification_source)->toBe('csv')
        ->and($email->verification_file)->toBe('lista_operacji.csv');
});

it('refuses verification-only import without an active mailbox for the bank', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $email = bankAssignmentTransaction('EXAMPLE BUYER', 1314.87);
    $email->update(['reference' => 'PRO-2026/11-000005', 'transaction_date' => '2026-11-27']);
    $email->message->mailbox->update(['active' => false]);

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'verify_only' => '1',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('error');

    expect($email->fresh()->verified_at)->toBeNull()
        ->and(BankTransaction::where('source', 'csv')->count())->toBe(0);
});

it('filters confirming and unconfirmed transfers on both lists', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $unconfirmed = bankAssignmentTransaction();
    $unconfirmed->update(['reference' => 'ONLY-EMAIL']);
    $confirmed = bankAssignmentTransaction();
    $confirmed->update(['reference' => 'CONFIRMED-CSV', 'verified_at' => now(), 'verification_source' => 'csv']);

    $this->get(route('admin.bank-payments.matches.index', ['verification' => 'unconfirmed']))
        ->assertOk()
        ->assertSee('ONLY-EMAIL')
        ->assertDontSee('CONFIRMED-CSV');

    $this->get(route('admin.bank-payments.transactions.index', ['verification' => 'confirmed']))
        ->assertOk()
        ->assertSee('CONFIRMED-CSV')
        ->assertDontSee('ONLY-EMAIL');
});

it('removes an unrelated transfer from the matching queue', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $transaction = bankAssignmentTransaction();

    $this->get(route('admin.bank-payments.matches.index'))
        ->assertOk()
        ->assertSee(route('admin.bank-payments.transactions.dismiss', $transaction), false);

    $this->delete(route('admin.bank-payments.transactions.dismiss', $transaction))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($transaction->fresh()->matching_status)->toBe('rejected')
        ->and($transaction->fresh()->matching_reason)->toBe(__('bank-payments::matches.not_service_reason'));
});

it('does not dismiss a booked transfer', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $transaction = bankAssignmentTransaction();
    $transaction->update(['matching_status' => 'imported']);

    $this->delete(route('admin.bank-payments.transactions.dismiss', $transaction))->assertNotFound();
});


it('imports an MT940 statement through the same import endpoint', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.sta'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.sta', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transactions = BankTransaction::where('source', 'mt940')->orderBy('id')->get();

    expect($transactions)->toHaveCount(2)
        ->and((float) $transactions[0]->amount)->toBe(553.5)
        ->and($transactions[0]->reference)->toBe('R2026/10/NR-157')
        ->and($transactions[0]->verified_at)->not->toBeNull()
        ->and($transactions[0]->verification_source)->toBe('mt940')
        ->and($transactions[0]->verificationLabel())->toBe(__('bank-payments::matches.verified_mt940'));
});


it('imports an ISO 20022 camt.053 file through the standard auto parser', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations-camt053.xml'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.xml', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transaction = BankTransaction::where('source', 'camt053')->firstOrFail();

    expect((float) $transaction->amount)->toBe(553.5)
        ->and($transaction->reference)->toBe('R2026/10/NR-157')
        ->and($transaction->verified_at)->not->toBeNull()
        ->and($transaction->verificationLabel())->toBe(__('bank-payments::matches.verified_camt053'));
});


it('imports a CSV through the Standard (auto) option', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transactions = BankTransaction::where('bank', 'standard')->where('source', 'csv')->orderBy('id')->get();

    expect($transactions)->toHaveCount(2)
        ->and($transactions[0]->reference)->toBe('PRO-2026/11-000005')
        ->and($transactions[1]->reference)->toBe('R2026/10/NR-157');
});

it('confirms an e-mail transfer from a Standard (auto) statement instead of storing it again', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $email = bankAssignmentTransaction('EXAMPLE BUYER', 1314.87);
    $email->update(['reference' => 'PRO-2026/11-000005', 'transaction_date' => '2026-11-27']);

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $email->refresh();

    expect($email->verified_at)->not->toBeNull()
        ->and($email->verification_source)->toBe('csv')
        ->and(BankTransaction::where('amount', 1314.87)->count())->toBe(1)
        ->and(BankTransaction::where('source', 'csv')->count())->toBe(1);
});

it('runs a verification-only import with the Standard (auto) option', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $email = bankAssignmentTransaction('EXAMPLE BUYER', 1314.87);
    $email->update(['reference' => 'PRO-2026/11-000005', 'transaction_date' => '2026-11-27']);

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'verify_only' => '1',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    expect($email->fresh()->verified_at)->not->toBeNull()
        ->and(BankTransaction::where('source', 'csv')->count())->toBe(0);
});

it('does not store a bank statement row again that a Standard (auto) import already stored', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('info');

    expect(BankTransaction::where('source', 'csv')->count())->toBe(2);
});

/*
 * #511's case, kept through the merge with the statement import: one chosen
 * status arrives as a string and whereIn() wants a list, so the filter
 * answered with a 500 - a TypeError on count() inside the query builder. The
 * layout assertions follow this page's own toolbar, which the statement import
 * rebuilt around the two filters.
 */
it('filters the matching queue by status without returning a 500', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $transaction = bankAssignmentTransaction();
    $transaction->update(['matching_status' => 'review']);

    $this->get(route('admin.bank-payments.matches.index', ['status' => 'review']))
        ->assertOk()
        ->assertSee('172,20')
        ->assertSee('class="bp-match-filters"', false)
        ->assertSee('name="verification"', false)
        ->assertSee(route('admin.bank-payments.payers.index'), false);

    $this->get(route('admin.bank-payments.matches.index', ['status' => '']))->assertOk();
});


it('keeps two genuinely identical statement rows and does not duplicate them on reimport', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/duplicate-identical-transfers.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('duplicate-transfers.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transactions = BankTransaction::where('bank', 'standard')->where('source', 'csv')->orderBy('id')->get();

    expect($transactions)->toHaveCount(2)
        ->and($transactions[0]->reference)->toBe('PRO-2026/11-000005')
        ->and($transactions[1]->reference)->toBe('PRO-2026/11-000005');

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('duplicate-transfers.csv', $contents),
    ])->assertRedirect()->assertSessionHas('info');

    expect(BankTransaction::where('bank', 'standard')->where('source', 'csv')->count())->toBe(2);
});

it('adds only the extra row when one identical transfer already exists', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $existing = bankAssignmentTransaction('EXAMPLE BUYER', 1314.87);
    $existing->update([
        'bank' => 'standard',
        'reference' => 'PRO-2026/11-000005',
        'transaction_date' => '2026-11-27',
    ]);

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/duplicate-identical-transfers.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'standard',
        'csv' => UploadedFile::fake()->createWithContent('duplicate-transfers.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $transactions = BankTransaction::where('bank', 'standard')->orderBy('id')->get();

    expect($transactions)->toHaveCount(2)
        ->and($transactions->where('source', 'csv'))->toHaveCount(1);
});

it('rejects one candidate invoice and keeps the transfer in the queue', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');
    [, $first] = bankAssignmentInvoice();
    [, $second] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    app(InvoiceMatcher::class)->match($transaction);

    expect($transaction->fresh()->matching_status)->toBe('ambiguous');

    $wrong = BankMatch::where('bank_transaction_id', $transaction->id)->where('invoice_id', $first->id)->firstOrFail();

    $this->post(route('admin.bank-payments.matches.reject', $wrong))->assertSessionHas('success');

    expect($wrong->fresh()->status)->toBe('rejected')
        ->and(BankMatch::where('invoice_id', $second->id)->value('status'))->toBe('proposed')
        ->and($transaction->fresh()->matching_status)->toBe('review');

    $this->get(route('admin.bank-payments.matches.index'))
        ->assertOk()
        ->assertSee($second->invoice_num);

    $last = BankMatch::where('bank_transaction_id', $transaction->id)->where('invoice_id', $second->id)->firstOrFail();

    $this->post(route('admin.bank-payments.matches.reject', $last))->assertSessionHas('success');

    expect($transaction->fresh()->matching_status)->toBe('unmatched');
});

it('restores a rejected transfer to the matching queue', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');
    [, $invoice] = bankAssignmentInvoice();
    $transaction = bankAssignmentTransaction();

    $this->delete(route('admin.bank-payments.transactions.dismiss', $transaction))
        ->assertRedirect()->assertSessionHas('success');

    expect($transaction->fresh()->matching_status)->toBe('rejected');

    $this->get(route('admin.bank-payments.matches.index'))
        ->assertOk()
        ->assertDontSee(route('admin.bank-payments.transactions.restore', $transaction), false);

    $this->get(route('admin.bank-payments.matches.index', ['status' => 'rejected']))
        ->assertOk()
        ->assertSee(route('admin.bank-payments.transactions.restore', $transaction), false);

    $this->post(route('admin.bank-payments.transactions.restore', $transaction))
        ->assertRedirect()->assertSessionHas('success');

    expect($transaction->fresh()->matching_status)->not->toBe('rejected')
        ->and(BankMatch::where('bank_transaction_id', $transaction->id)->where('invoice_id', $invoice->id)->exists())->toBeTrue();
});

it('does not restore a booked transfer', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $transaction = bankAssignmentTransaction();
    $transaction->update(['matching_status' => 'imported']);

    $this->post(route('admin.bank-payments.transactions.restore', $transaction))->assertNotFound();
});

/*
 * #519's case, kept through the merge: the admin layout prints the flash for
 * every page, so the addon's own copy made every import result appear twice.
 */
it('shows the import result once on the dashboard', function () {
    bankAssignmentBoot();
    $this->actingAs(Admin::factory()->create(), 'admin');

    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));

    $this->post(route('admin.bank-payments.import.csv'), [
        'bank' => 'nest_bank',
        'csv' => UploadedFile::fake()->createWithContent('lista_operacji.csv', $contents),
    ])->assertRedirect()->assertSessionHas('success');

    $html = $this->get(route('admin.bank-payments.index'))->assertOk()->getContent();

    expect(substr_count($html, 'alert alert-success'))->toBe(1);
});
