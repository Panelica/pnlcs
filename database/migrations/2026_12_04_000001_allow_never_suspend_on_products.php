<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // integer, not smallInteger: the column was unsignedSmallInteger, so it
        // holds up to 65535, and signed smallInteger stops at 32767. A stored
        // value above that would fail the update on a strict server, and an
        // update that stops is the one thing a release may not do. -1 is the
        // only negative value the product uses.
        Schema::table('products', function (Blueprint $table) {
            $table->integer('suspend_after_days')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The opt-out cannot be stored in an unsigned column, and a column the
        // data does not fit is a rollback that fails halfway. Those products go
        // back to "no choice made", which is what they were before the feature.
        DB::table('products')->where('suspend_after_days', '<', 0)->update(['suspend_after_days' => null]);

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedSmallInteger('suspend_after_days')->nullable()->change();
        });
    }
};
