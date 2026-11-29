<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Addons\BankPayments\Support\TransferTitle;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('bank_transactions')
            ->where('reference', 'like', '%Nr faktury:%')
            ->orderBy('id')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $parsed = TransferTitle::parse((string) $row->reference);
                    $raw = json_decode((string) ($row->raw_payload ?? '[]'), true);
                    $raw = is_array($raw) ? $raw : [];

                    DB::table('bank_transactions')->where('id', $row->id)->update([
                        'reference' => $parsed['reference'],
                        'raw_payload' => json_encode(array_merge($raw, $parsed['meta']), JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The original combined title is not recoverable; the split-VAT
        // metadata remains in raw_payload.
    }
};
