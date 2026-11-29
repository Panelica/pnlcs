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
            $table->foreignId('bank_message_id')->nullable()->change();
            $table->string('source', 20)->default('email')->after('bank_message_id');
            $table->string('import_file')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        // Rows without an e-mail message can only have come from a statement
        // import. They are removed before restoring the NOT NULL column.
        DB::table('bank_transactions')->whereNull('bank_message_id')->delete();

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropColumn(['source', 'import_file']);
            $table->foreignId('bank_message_id')->nullable(false)->change();
        });
    }
};
