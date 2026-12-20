<?php

use App\Models\EmailTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * The mailbox usage warning (MailboxUsageWarningService) binds to this
 * template through EmailTemplateService::MAP, so an operator can reword it or
 * switch it off. Created through the model: EmailTemplateObserver copies it
 * into every other language, with the shipped translation where there is one.
 * EmailTemplateSeeder covers fresh installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (EmailTemplate::where('name', 'Mailbox Usage Warning')->where('language', 'en')->exists()) {
            return;
        }

        EmailTemplate::create([
            'type' => 'product',
            'name' => 'Mailbox Usage Warning',
            'language' => 'en',
            'subject' => 'Mailboxes almost full on {service_domain} - {CompanyName}',
            'message' => "Dear {client_name},\n\nthese mailboxes of your service {product_name} ({service_domain}) are close to their size limit:\n\n{mailbox_list}\n\nA full mailbox refuses new messages, and whoever writes to it gets an error. To keep them working, delete or archive old messages, starting with the ones that carry attachments, the sent mail and the trash.\n\n{CompanyName}",
        ]);
    }

    public function down(): void
    {
        EmailTemplate::where('name', 'Mailbox Usage Warning')->delete();
    }
};
