<?php

use App\Models\EmailTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * The credit note email (CreditNoteMail) binds to this template through
 * EmailTemplateService::MAP, so an operator can reword it or switch it off.
 * Created through the model: EmailTemplateObserver copies it into every
 * other language, with the shipped translation where there is one.
 * EmailTemplateSeeder covers fresh installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (EmailTemplate::where('name', 'Credit Note')->where('language', 'en')->exists()) {
            return;
        }

        EmailTemplate::create([
            'type' => 'invoice',
            'name' => 'Credit Note',
            'language' => 'en',
            'subject' => 'Credit note {credit_note_num}',
            'message' => "Dear {client_name},\n\nWe have issued a credit note for invoice {invoice_num} of {invoice_date}, for the amount returned to you.\n\nCredit note number: {credit_note_num}\nAmount: {credit_note_total}\n\nThe credit note is attached to this email as a PDF.\n\n{CompanyName}",
        ]);
    }

    public function down(): void
    {
        EmailTemplate::where('name', 'Credit Note')->delete();
    }
};
