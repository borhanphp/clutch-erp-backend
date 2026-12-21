<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders placed on the web shop: where to deliver, what delivery costs and how the shopper pays.
     */
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->decimal('delivery_charge', 10, 2)->default(0)->after('tax_total');
            $table->string('delivery_zone', 16)->nullable()->after('delivery_charge'); // inside_dhaka, outside_dhaka
            $table->string('payment_method', 32)->nullable()->after('delivery_zone');
            $table->string('shipping_name', 120)->nullable()->after('payment_method');
            $table->string('shipping_phone', 40)->nullable()->after('shipping_name');
            $table->string('shipping_email')->nullable()->after('shipping_phone');
            $table->string('shipping_address', 500)->nullable()->after('shipping_email');
            $table->string('shipping_area', 120)->nullable()->after('shipping_address');
            // Shoppers follow their order with this secret link instead of an account.
            $table->string('public_token', 48)->nullable()->unique()->after('shipping_area');
            // The checkout's own id for the attempt, so a double-submitted order is only placed once.
            $table->string('checkout_key', 64)->nullable()->after('public_token');
            $table->unique(['company_id', 'checkout_key']);
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'checkout_key']);
            $table->dropUnique(['public_token']);
            $table->dropColumn([
                'delivery_charge', 'delivery_zone', 'payment_method', 'shipping_name', 'shipping_phone',
                'shipping_email', 'shipping_address', 'shipping_area', 'public_token', 'checkout_key',
            ]);
        });
    }
};
