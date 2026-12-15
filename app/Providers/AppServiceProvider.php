<?php

namespace App\Providers;

use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::morphMap([
            'purchase_order' => PurchaseOrder::class,
            'sales_order' => SalesOrder::class,
            'stock_transfer' => StockTransfer::class,
            'stock_adjustment' => StockAdjustment::class,
        ]);
    }
}
