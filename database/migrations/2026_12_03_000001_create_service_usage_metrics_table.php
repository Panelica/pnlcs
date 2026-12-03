<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_usage_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->string('metric_key', 64);
            $table->string('label');
            $table->string('unit', 16)->default('count');
            $table->string('icon', 64)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->bigInteger('used')->nullable();
            $table->bigInteger('limit')->nullable();
            $table->timestamp('measured_at')->nullable();
            $table->timestamps();

            $table->unique(['service_id', 'metric_key']);
            $table->index(['service_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_usage_metrics');
    }
};
