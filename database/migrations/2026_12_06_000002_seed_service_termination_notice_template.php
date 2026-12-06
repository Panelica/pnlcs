<?php

use App\Models\EmailTemplate;
use Illuminate\Database\Migrations\Migration;

// The notice a product with notice days sends before a suspended service is
// ended binds to this template through EmailTemplateService::MAP, so an
// operator can reword it like every other customer email. EmailTemplateSeeder
// covers fresh installs; this puts the same row on installs that already
// exist. Created through the model, not DB::table, so EmailTemplateObserver
// gives every other language its copy (the shipped translation where there
// is one).
return new class extends Migration
{
    public function up(): void
    {
        if (EmailTemplate::where('name', 'Service Termination Notice')->where('language', 'en')->exists()) {
            return;
        }

        EmailTemplate::create([
            'type' => 'product',
            'name' => 'Service Termination Notice',
            'language' => 'en',
            'subject' => 'Service ending on {termination_date} - {product_name}',
            'message' => "Dear {client_name},\n\nYour service is suspended over an unpaid invoice and ends on {termination_date}.\n\nProduct: {product_name} {service_domain}\n\nIf the invoice is paid before {termination_date}, the service is switched back on and does not end.\n\nIf you believe this is an error, please contact our support team.\n\n{CompanyName}",
        ]);
    }

    public function down(): void
    {
        EmailTemplate::where('name', 'Service Termination Notice')->delete();
    }
};
