<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('auto_reorder_enabled')->default(true);
            $table->decimal('reorder_service_level', 5, 2)->default(95);
            $table->unsignedSmallInteger('reorder_cover_days')->default(14);
            $table->string('auto_po_status', 16)->default('draft'); // draft | ordered
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedSmallInteger('lead_time_days')->default(7);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('preferred_supplier_id')->nullable()->after('unit_id')->constrained('suppliers')->nullOnDelete();
            $table->unsignedSmallInteger('lead_time_days')->nullable()->after('reorder_quantity');
            $table->boolean('auto_reorder')->default(false)->after('lead_time_days');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('source', 16)->default('manual')->after('status'); // manual | auto | planner
            $table->index(['branch_id', 'supplier_id', 'status', 'source']);
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'supplier_id', 'status', 'source']);
            $table->dropColumn('source');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preferred_supplier_id');
            $table->dropColumn(['lead_time_days', 'auto_reorder']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('lead_time_days');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['auto_reorder_enabled', 'reorder_service_level', 'reorder_cover_days', 'auto_po_status']);
        });
    }
};
