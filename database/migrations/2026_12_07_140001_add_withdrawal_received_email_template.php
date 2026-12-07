<?php

use App\Models\EmailTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * The receipt of a consumer's online withdrawal (OrderWithdrawalReceivedMail)
 * binds to this template through EmailTemplateService::MAP, so an operator can
 * reword it; ApplyEmailTemplate never lets it be switched off. Created through
 * the model: EmailTemplateObserver copies it into every other language, with
 * the shipped translation where there is one. EmailTemplateSeeder covers
 * fresh installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (EmailTemplate::where('name', 'Withdrawal Received')->where('language', 'en')->exists()) {
            return;
        }

        EmailTemplate::create([
            'type' => 'general',
            'name' => 'Withdrawal Received',
            'language' => 'en',
            'subject' => 'We received your withdrawal from order {order_num}',
            'message' => "Dear {client_name},\n\nWe received your withdrawal from order {order_num} on {withdrawal_date} at {withdrawal_time}.\n\nWe will close the services of the order and, within 14 days from today, refund what you paid, less the part of the service you have already received. Domains already registered or transferred and certificates already issued are excluded.\n\n{CompanyName}",
        ]);
    }

    public function down(): void
    {
        EmailTemplate::where('name', 'Withdrawal Received')->delete();
    }
};
