<?php

use Modules\Addons\BankPayments\Services\Statements\Mt940Parser;

it('parses incoming MT940 credits and ignores debits', function () {
    $contents = file_get_contents(base_path('tests/Fixtures/BankPayments/nest-bank-operations.sta'));
    $rows = (new Mt940Parser)->parse($contents, 'lista_operacji.sta');

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['amount'])->toBe(553.5)
        ->and($rows[0]['currency'])->toBe('PLN')
        ->and($rows[0]['transaction_date'])->toBe('2026-11-02')
        ->and($rows[0]['sender_name'])->toContain('EURO-PARK')
        ->and($rows[0]['sender_account'])->toBe('24102010260000110205091980')
        ->and($rows[0]['recipient_account'])->toBe('PL11111111111111111111111111')
        ->and($rows[0]['reference'])->toBe('R2026/10/NR-157')
        ->and($rows[0]['raw_payload']['split_payment'])->toBeTrue()
        ->and($rows[0]['raw_payload']['vat_amount'])->toBe(103.5)
        ->and($rows[0]['raw_payload']['identifier'])->toBe('6482409327')
        ->and($rows[1]['amount'])->toBe(1314.87)
        ->and($rows[1]['reference'])->toBe('PRO-2026/11-000005')
        ->and($rows[1]['raw_payload']['parser'])->toBe('mt940');
});
