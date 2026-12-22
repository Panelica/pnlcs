<?php

use App\Models\Language;
use Illuminate\Database\Migrations\Migration;

/**
 * Bulgarian (lang/bg, database/data/email_templates/bg.php).
 *
 * The language list is seeded once at install, so an existing install gets
 * the new row here. It is created switched off, like every language the
 * seeder adds; the operator switches it on under Languages. Creating it
 * through the model lets LanguageObserver give it the shipped Bulgarian email
 * templates.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Language::where('code', 'bg')->exists()) {
            return;
        }

        Language::create([
            'code' => 'bg',
            'name' => 'Bulgarian',
            'native_name' => 'Български',
            'flag_code' => 'bg',
            'direction' => 'ltr',
            'is_active' => false,
            'sort_order' => (int) Language::max('sort_order') + 1,
        ]);
    }

    public function down(): void
    {
        // The row and its email templates may have been edited since; leave them.
    }
};
