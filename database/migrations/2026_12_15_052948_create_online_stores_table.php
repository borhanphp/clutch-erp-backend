<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One public web shop per company.
     */
    public function up(): void
    {
        Schema::create('online_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->string('slug', 64)->unique();
            $table->string('domain')->nullable()->unique();
            $table->string('name');
            $table->string('tagline')->nullable();
            $table->foreignId('fulfilment_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email')->nullable();
            $table->string('address')->nullable();
            $table->decimal('delivery_charge_inside', 10, 2)->default(60);
            $table->decimal('delivery_charge_outside', 10, 2)->default(120);
            $table->decimal('free_delivery_over', 14, 2)->nullable();
            $table->boolean('cash_on_delivery')->default(true);
            $table->unsignedSmallInteger('low_stock_threshold')->default(5);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_stores');
    }
};
