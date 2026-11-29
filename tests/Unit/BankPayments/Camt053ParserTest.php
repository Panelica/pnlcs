<?php

use Modules\Addons\BankPayments\Services\Statements\Camt053Parser;

it('parses a valid camt.053.001.08 credit and cleans the split-VAT reference', function () {
    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations-camt053.xml'));
    $rows = (new Camt053Parser)->parse($contents, 'camt053.xml');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['amount'])->toBe(553.5)
        ->and($rows[0]['currency'])->toBe('PLN')
        ->and($rows[0]['transaction_date'])->toBe('2026-11-02')
        ->and($rows[0]['sender_name'])->toContain('EURO-PARK')
        ->and($rows[0]['sender_account'])->toBe('DE75512108001245126199')
        ->and($rows[0]['recipient_account'])->toBe('PL61109010140000071219812874')
        ->and($rows[0]['reference'])->toBe('R2026/10/NR-157')
        ->and($rows[0]['raw_payload']['parser'])->toBe('camt053')
        ->and($rows[0]['raw_payload']['split_payment'])->toBeTrue()
        ->and($rows[0]['raw_payload']['vat_amount'])->toBe(103.5);
});

it('rejects an XML document that does not match the official schema', function () {
    app('translator')->addNamespace('bank-payments', base_path('modules/Addons/BankPayments/lang'));

    expect(fn () => (new Camt053Parser)->parse('<Document><Bad/></Document>', 'bad.xml'))
        ->toThrow(InvalidArgumentException::class, __('bank-payments::dashboard.import_invalid_camt'));

    expect(__('bank-payments::dashboard.import_invalid_camt'))->not->toBe('bank-payments::dashboard.import_invalid_camt');
});
