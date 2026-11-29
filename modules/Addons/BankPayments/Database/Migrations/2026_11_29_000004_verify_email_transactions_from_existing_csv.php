<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('bank_transactions')
            ->where('source', 'csv')
            ->whereNotNull('verified_at')
            ->orderBy('id')
            ->chunkById(100, function ($csvRows): void {
                foreach ($csvRows as $csv) {
                    if (! DB::table('bank_mailboxes')
                        ->where('bank', $csv->bank)
                        ->where('active', true)
                        ->exists()) {
                        continue;
                    }

                    $query = DB::table('bank_transactions')
                        ->where('source', 'email')
                        ->whereNull('verified_at')
                        ->where('bank', $csv->bank)
                        ->whereDate('transaction_date', $csv->transaction_date)
                        ->where('amount', $csv->amount)
                        ->where('currency', $csv->currency);

                    if ($csv->reference === null || $csv->reference === '') {
                        $query->where(function ($inner): void {
                            $inner->whereNull('reference')->orWhere('reference', '');
                        });
                    } else {
                        $query->where('reference', $csv->reference);
                    }

                    $query->update([
                        'verified_at' => $csv->verified_at,
                        'verification_source' => 'csv',
                        'verification_file' => $csv->verification_file,
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Verification inferred from an existing CSV row is intentionally kept.
    }
};
