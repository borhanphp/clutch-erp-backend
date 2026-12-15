<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 32);
            $table->string('status', 16)->default('received')->index(); // received, in_progress, ready, delivered, cancelled
            $table->date('received_date');

            // Intake — what the customer handed over.
            $table->string('customer_name');
            $table->string('customer_phone', 40);
            $table->string('device_brand', 80);
            $table->string('device_model', 120)->nullable();
            $table->string('imei_1', 32)->nullable()->index();
            $table->string('imei_2', 32)->nullable();
            $table->json('accessories')->nullable(); // phone, sim, memory_card, charger, box, other
            $table->string('accessories_note')->nullable();
            $table->text('problem');
            $table->text('condition_notes')->nullable();
            $table->date('estimated_delivery_date')->nullable();
            $table->decimal('estimated_cost', 14, 2)->nullable();
            $table->decimal('advance_paid', 14, 2)->default(0);

            // Repair — what was done and what it costs.
            $table->text('work_done')->nullable();
            $table->decimal('service_charge', 14, 2)->default(0);
            $table->decimal('parts_total', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('cost_total', 14, 2)->default(0); // parts at average cost, captured on completion
            $table->decimal('paid_on_delivery', 14, 2)->default(0);
            $table->unsignedSmallInteger('warranty_days')->nullable();
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('delivered_at')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'customer_phone']);
        });

        Schema::create('service_job_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('unit_cost', 14, 4)->default(0); // captured on completion
            $table->decimal('line_total', 14, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_job_items');
        Schema::dropIfExists('service_jobs');
    }
};
