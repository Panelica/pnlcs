<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 32);
            $table->unsignedBigInteger('owner_id');
            $table->string('module', 64);
            $table->string('key', 64);
            $table->text('value');
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'module', 'key'], 'module_credentials_unique');
            $table->index(['owner_type', 'owner_id', 'module'], 'module_credentials_owner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_credentials');
    }
};
