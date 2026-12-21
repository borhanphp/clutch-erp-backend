<?php

namespace App\Providers;

use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

        // The website renders pages on its server, so many shoppers can share one address.
        RateLimiter::for('shop', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        // Placing orders: the website passes on each shopper's address, with an overall cap per server as a backstop.
        RateLimiter::for('shop-orders', fn (Request $request) => [
            Limit::perMinute(6)->by('shopper:'.$request->ip().'|'.$request->header('X-Shopper-Ip', '')),
            Limit::perMinute(120)->by('server:'.$request->ip()),
        ]);
    }
}
