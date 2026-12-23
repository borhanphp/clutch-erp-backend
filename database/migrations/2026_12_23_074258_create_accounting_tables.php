<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts: where the money is (cash drawers, bank and mobile banking accounts), every movement
 * in and out of them, shop expenses, and payments to suppliers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete(); // a branch's cash drawer
            $table->string('name', 80);
            $table->string('type', 16); // cash, bank, mobile_banking
            $table->string('account_number', 64)->nullable();
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('spent_on')->index();
            $table->string('payee', 120)->nullable();
            $table->string('reference', 120)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('money_account_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('paid_on')->index();
            $table->string('reference', 120)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The ledger: one signed row per movement of money in an account. A balance is the
        // account's opening balance plus the sum of its entries.
        Schema::create('account_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('money_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->date('entry_date');
            $table->string('type', 24); // customer_payment, supplier_payment, expense, transfer, deposit, withdrawal
            $table->decimal('amount', 14, 2); // positive = money in, negative = money out
            $table->nullableMorphs('source');
            $table->string('description', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['money_account_id', 'entry_date', 'id']);
            $table->index(['company_id', 'entry_date']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('money_account_id')->nullable()->after('method')->constrained()->nullOnDelete();
            $table->string('kind', 8)->default('sale')->after('payable_id'); // sale: taken at the sale or delivery; due: collected later
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->decimal('paid_total', 14, 2)->default(0)->after('total');
        });

        Schema::table('service_jobs', function (Blueprint $table) {
            $table->decimal('paid_later', 14, 2)->default(0)->after('paid_on_delivery');
        });
    }

    public function down(): void
    {
        Schema::table('service_jobs', fn (Blueprint $table) => $table->dropColumn('paid_later'));
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('paid_total'));
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('money_account_id');
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('account_entries');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('money_accounts');
    }
};
