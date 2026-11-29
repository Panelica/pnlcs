<?php

use Modules\Addons\BankPayments\Services\Csv\NestBankCsvParser;

it('parses the Nest Bank operation-history CSV', function () {
    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.csv'));
    $rows = (new NestBankCsvParser)->parse($contents, 'lista_operacji.csv');

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['amount'])->toBe(1314.87)
        ->and($rows[0]['currency'])->toBe('PLN')
        ->and($rows[0]['transaction_date'])->toBe('2026-11-27')
        ->and($rows[0]['sender_name'])->toBe('EXAMPLE BUYER')
        ->and($rows[0]['sender_account'])->toBe('22222222222222222222222222')
        ->and($rows[0]['recipient_account'])->toBe('11111111111111111111111111')
        ->and($rows[0]['reference'])->toBe('PRO-2026/11-000005')
        ->and($rows[1]['amount'])->toBe(553.5)
        ->and($rows[1]['transaction_date'])->toBe('2026-11-02')
        ->and($rows[1]['reference'])->toBe('R2026/10/NR-157')
        ->and($rows[1]['raw_payload']['parser'])->toBe('nest_bank_csv')
        ->and($rows[1]['raw_payload']['split_payment'])->toBeTrue()
        ->and($rows[1]['raw_payload']['invoice_number'])->toBe('R2026/10/NR-157')
        ->and($rows[1]['raw_payload']['vat_amount'])->toBe(103.5)
        ->and($rows[1]['raw_payload']['identifier'])->toBe('6482409327');
});
