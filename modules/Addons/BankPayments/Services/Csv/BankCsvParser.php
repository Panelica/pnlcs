<?php

namespace Modules\Addons\BankPayments\Services\Csv;

use Modules\Addons\BankPayments\Services\Statements\BankStatementParser;

interface BankCsvParser extends BankStatementParser
{
    /**
     * @return array<int, array{
     *     amount: float,
     *     currency: string,
     *     transaction_date: string|null,
     *     sender_name: string|null,
     *     sender_account: string|null,
     *     recipient_account: string|null,
     *     reference: string|null,
     *     raw_payload: array<string, mixed>
     * }>
     */
    public function parse(string $contents, string $filename): array;
}
