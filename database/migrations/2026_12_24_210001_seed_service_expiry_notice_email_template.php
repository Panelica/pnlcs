<?php

use App\Models\EmailTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * The expiry notice (ServiceExpiryNoticeService) binds to this template
 * through EmailTemplateService::MAP, so an operator can reword it or switch
 * it off. Created through the model: EmailTemplateObserver copies it into
 * every other language, with the shipped translation where there is one.
 * EmailTemplateSeeder covers fresh installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (EmailTemplate::where('name', 'Service Expiry Notice')->where('language', 'en')->exists()) {
            return;
        }

        EmailTemplate::create([
            'type' => 'product',
            'name' => 'Service Expiry Notice',
            'language' => 'en',
            'subject' => 'Your service ends on {service_end_date} - {product_name}',
            'message' => "Dear {client_name},\n\nyour service {product_name} {service_domain} ends on {service_end_date}, in {days_remaining} day(s), and is not renewed.\n\n{expiry_reason}\n\n{CompanyName}",
        ]);
    }

    public function down(): void
    {
        EmailTemplate::where('name', 'Service Expiry Notice')->delete();
    }
};
