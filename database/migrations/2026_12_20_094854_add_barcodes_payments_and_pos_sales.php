<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Barcode scanning and point of sale: a barcode identifies one product per company,
     * sales record where they were made (POS or a sales order) and how much was paid, and
     * every payment taken — at the till or when a repaired device is collected — is kept
     * with its method (cash, card, mobile banking, …).
     */
    public function up(): void
    {
        $duplicates = DB::table('products')
            ->whereNotNull('barcode')
            ->groupBy('company_id', 'barcode')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('barcode');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('These barcodes are used by more than one product; give each product its own barcode, then migrate again: '.$duplicates->implode(', '));
        }

        Schema::table('products', function (Blueprint $table) {
            $table->unique(['company_id', 'barcode']);
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('channel', 16)->default('order')->after('status')->index(); // order, pos
            $table->decimal('paid_total', 14, 2)->default(0)->after('cost_total');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->morphs('payable');
            $table->string('method', 24); // cash, card, mobile_banking, bank_transfer, cheque, other
            $table->decimal('amount', 14, 2);
            $table->string('reference', 120)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->index();
            $table->timestamps();
            $table->index(['company_id', 'method']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropIndex(['channel']);
            $table->dropColumn(['channel', 'paid_total']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'barcode']);
        });
    }
};
