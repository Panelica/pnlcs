<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether cancelling this invoice leaves its renewals to be raised again.
 *
 * Cancelling a renewal invoice has meant two different things with one button.
 * Staff who void an invoice that was wrong - wrong amount, tax or currency -
 * want the nightly run to raise a corrected one, which is what it does. Staff
 * who void an invoice the customer should never have been sent want it to stay
 * voided, and instead it came back the next night, and the night after, with
 * overdue marking, late fees, reminders and the suspension chain following
 * every reissue.
 *
 * This records which was meant. True, the default and what every existing
 * invoice keeps, is the behaviour as it was: the renewal is raised again. False
 * is set only by cancelling with "do not raise these renewals again", and only
 * holds back the period the cancelled invoice covered - the service keeps its
 * due date, and when that date moves on to the next period the next invoice is
 * raised as usual.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'rebill_renewals')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->boolean('rebill_renewals')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'rebill_renewals')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('rebill_renewals');
            });
        }
    }
};
