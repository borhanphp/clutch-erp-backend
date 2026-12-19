<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Publishing fields for the web shop, plus stock held for confirmed orders.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('slug')->nullable()->after('name');
            $table->boolean('is_online')->default(false)->after('is_active');
            $table->boolean('is_featured')->default(false)->after('is_online');
            $table->decimal('compare_at_price', 14, 2)->nullable()->after('sell_price');
            $table->text('online_description')->nullable()->after('description');
            $table->unique(['company_id', 'slug']);
            $table->index(['company_id', 'is_online', 'is_active']);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->string('slug')->nullable()->after('name');
            $table->boolean('is_online')->default(true)->after('color');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('is_online');
            $table->unique(['company_id', 'slug']);
        });

        Schema::table('branch_stocks', function (Blueprint $table) {
            $table->decimal('reserved_quantity', 14, 3)->default(0)->after('quantity');
        });

        $this->backfillSlugs('products');
        $this->backfillSlugs('categories');
        $this->backfillReservations();
    }

    public function down(): void
    {
        Schema::table('branch_stocks', function (Blueprint $table) {
            $table->dropColumn('reserved_quantity');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'slug']);
            $table->dropColumn(['slug', 'is_online', 'sort_order']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'slug']);
            $table->dropIndex(['company_id', 'is_online', 'is_active']);
            $table->dropColumn(['slug', 'is_online', 'is_featured', 'compare_at_price', 'online_description']);
        });
    }

    private function backfillSlugs(string $table): void
    {
        $taken = [];

        DB::table($table)->orderBy('id')->get(['id', 'company_id', 'name'])->each(function (object $row) use ($table, &$taken): void {
            $base = Str::slug($row->name) ?: 'item';
            $slug = $base;

            for ($suffix = 2; isset($taken[$row->company_id][$slug]); $suffix++) {
                $slug = "{$base}-{$suffix}";
            }

            $taken[$row->company_id][$slug] = true;
            DB::table($table)->where('id', $row->id)->update(['slug' => $slug]);
        });
    }

    /**
     * Confirmed but unshipped sales orders already promise their stock.
     */
    private function backfillReservations(): void
    {
        DB::table('sales_order_items')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->where('sales_orders.status', 'confirmed')
            ->groupBy('sales_orders.branch_id', 'sales_order_items.product_id')
            ->selectRaw('sales_orders.branch_id, sales_order_items.product_id, SUM(sales_order_items.quantity) as reserved')
            ->get()
            ->each(fn (object $row) => DB::table('branch_stocks')
                ->where('branch_id', $row->branch_id)
                ->where('product_id', $row->product_id)
                ->update(['reserved_quantity' => $row->reserved]));
    }
};
