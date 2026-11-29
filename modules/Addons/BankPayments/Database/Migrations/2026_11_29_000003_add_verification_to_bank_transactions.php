<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('matched_at');
            $table->string('verification_source', 20)->nullable()->after('verified_at');
            $table->string('verification_file')->nullable()->after('verification_source');

            $table->index('verified_at');
        });

        // A CSV row is a bank-statement fact; rows imported before this
        // migration were stored without a separate verification timestamp.
        DB::table('bank_transactions')
            ->where('source', 'csv')
            ->update([
                'verified_at' => DB::raw('created_at'),
                'verification_source' => 'csv',
                'verification_file' => DB::raw('import_file'),
            ]);
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropIndex(['verified_at']);
            $table->dropColumn(['verified_at', 'verification_source', 'verification_file']);
        });
    }
};
