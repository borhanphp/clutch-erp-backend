<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ContextController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DueController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\MoneyAccountController;
use App\Http\Controllers\Api\OnlineStoreController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductImageController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\ReorderController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalesOrderController;
use App\Http\Controllers\Api\ServiceJobController;
use App\Http\Controllers\Api\StockAdjustmentController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\StockTransferController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Platform\AuthController as PlatformAuthController;
use App\Http\Controllers\Platform\OrganizationController as PlatformOrganizationController;
use App\Http\Controllers\Store\CatalogController;
use App\Http\Controllers\Store\CheckoutController;
use App\Http\Controllers\Store\ShopController;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('auth.login');

// Public web shop API. The website names its shop in the X-Store header.
Route::prefix('store/v1')->name('store.')->middleware(['throttle:shop', 'shop'])->group(function (): void {
    Route::get('/', [ShopController::class, 'show'])->name('show');
    Route::get('categories', [CatalogController::class, 'categories'])->name('categories');
    Route::get('products', [CatalogController::class, 'products'])->name('products.index');
    Route::get('products/{slug}', [CatalogController::class, 'product'])->name('products.show');
    Route::post('cart', [CheckoutController::class, 'quote'])->name('cart.quote');
    Route::post('orders', [CheckoutController::class, 'store'])->middleware('throttle:shop-orders')->name('orders.store');
    Route::get('orders/{token}', [CheckoutController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->name('orders.show');
});

// Admin panel: platform admins register and look after organizations.
Route::prefix('platform')->name('platform.')->group(function (): void {
    Route::post('auth/login', [PlatformAuthController::class, 'login'])->middleware('throttle:10,1')->name('auth.login');

    Route::middleware(['auth:sanctum', 'account:platform'])->group(function (): void {
        Route::get('auth/me', [PlatformAuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [PlatformAuthController::class, 'logout'])->name('auth.logout');
        Route::apiResource('organizations', PlatformOrganizationController::class)->except('destroy');
    });
});

Route::middleware(['auth:sanctum', 'account:staff'])->group(function (): void {
    Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::put('auth/profile', [AuthController::class, 'updateProfile'])->name('auth.profile');
    Route::post('auth/avatar', [AuthController::class, 'uploadAvatar'])->name('auth.avatar.store');
    Route::delete('auth/avatar', [AuthController::class, 'removeAvatar'])->name('auth.avatar.destroy');
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::get('context', ContextController::class)->name('context');

    // Organization-level administration (not scoped to the selected company).
    Route::get('organization', [OrganizationController::class, 'show'])->name('organization.show');
    Route::put('organization', [OrganizationController::class, 'update'])->name('organization.update');
    Route::post('organization/logo', [OrganizationController::class, 'uploadLogo'])->name('organization.logo.store');
    Route::delete('organization/logo', [OrganizationController::class, 'removeLogo'])->name('organization.logo.destroy');
    Route::apiResource('companies', CompanyController::class);
    Route::post('companies/{company}/logo', [CompanyController::class, 'uploadLogo'])->name('companies.logo.store');
    Route::delete('companies/{company}/logo', [CompanyController::class, 'removeLogo'])->name('companies.logo.destroy');
    Route::apiResource('branches', BranchController::class);
    Route::apiResource('users', UserController::class);
    Route::post('users/{user}/avatar', [UserController::class, 'uploadAvatar'])->name('users.avatar.store');
    Route::delete('users/{user}/avatar', [UserController::class, 'removeAvatar'])->name('users.avatar.destroy');

    // Everything below is scoped by the X-Company-Id / X-Branch-Id headers.
    Route::middleware('tenant')->group(function (): void {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('branch-directory', [BranchController::class, 'directory'])->name('branches.directory');

        Route::apiResource('categories', CategoryController::class)->except('show');
        Route::apiResource('units', UnitController::class)->except('show');
        Route::get('products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
        Route::get('products/scan', [ProductController::class, 'scan'])->name('products.scan');
        Route::get('products/next-barcode', [ProductController::class, 'nextBarcode'])->name('products.next-barcode');
        Route::post('products/import', [ProductController::class, 'import'])->name('products.import');
        Route::apiResource('products', ProductController::class);
        Route::post('products/{product}/images', [ProductImageController::class, 'store'])->name('products.images.store');
        Route::put('products/{product}/images/order', [ProductImageController::class, 'reorder'])->name('products.images.reorder');
        Route::put('products/{product}/images/{image}', [ProductImageController::class, 'update'])->name('products.images.update');
        Route::delete('products/{product}/images/{image}', [ProductImageController::class, 'destroy'])->name('products.images.destroy');

        Route::get('online-store', [OnlineStoreController::class, 'show'])->name('online-store.show');
        Route::put('online-store', [OnlineStoreController::class, 'update'])->name('online-store.update');
        Route::apiResource('suppliers', SupplierController::class)->parameters(['suppliers' => 'id']);
        Route::apiResource('customers', CustomerController::class)->parameters(['customers' => 'id']);

        Route::get('stock', [StockController::class, 'index'])->name('stock.index');
        Route::get('movements', [StockMovementController::class, 'index'])->name('movements.index');

        Route::apiResource('purchase-orders', PurchaseOrderController::class);
        Route::post('purchase-orders/{purchase_order}/order', [PurchaseOrderController::class, 'order'])->name('purchase-orders.order');
        Route::post('purchase-orders/{purchase_order}/receive', [PurchaseOrderController::class, 'receive'])->name('purchase-orders.receive');
        Route::post('purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');

        Route::prefix('reorder')->name('reorder.')->group(function (): void {
            Route::get('plan', [ReorderController::class, 'plan'])->name('plan');
            Route::get('products/{product}', [ReorderController::class, 'product'])->name('product');
            Route::post('run', [ReorderController::class, 'run'])->name('run');
            Route::post('purchase-orders', [ReorderController::class, 'createOrders'])->name('purchase-orders');
            Route::post('auto-reorder', [ReorderController::class, 'toggleProducts'])->name('auto-reorder');
            Route::get('settings', [ReorderController::class, 'settings'])->name('settings');
            Route::put('settings', [ReorderController::class, 'updateSettings'])->name('settings.update');
        });

        Route::apiResource('sales-orders', SalesOrderController::class);
        Route::post('sales-orders/{sales_order}/confirm', [SalesOrderController::class, 'confirm'])->name('sales-orders.confirm');
        Route::post('sales-orders/{sales_order}/fulfil', [SalesOrderController::class, 'fulfil'])->name('sales-orders.fulfil');
        Route::post('sales-orders/{sales_order}/cancel', [SalesOrderController::class, 'cancel'])->name('sales-orders.cancel');

        Route::post('pos/sales', [PosController::class, 'store'])->name('pos.sales.store');

        Route::get('service-jobs/scan', [ServiceJobController::class, 'scan'])->name('service-jobs.scan');
        Route::apiResource('service-jobs', ServiceJobController::class);
        Route::post('service-jobs/{service_job}/start', [ServiceJobController::class, 'start'])->name('service-jobs.start');
        Route::post('service-jobs/{service_job}/complete', [ServiceJobController::class, 'complete'])->name('service-jobs.complete');
        Route::post('service-jobs/{service_job}/deliver', [ServiceJobController::class, 'deliver'])->name('service-jobs.deliver');
        Route::post('service-jobs/{service_job}/cancel', [ServiceJobController::class, 'cancel'])->name('service-jobs.cancel');

        Route::apiResource('transfers', StockTransferController::class);
        Route::post('transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch'])->name('transfers.dispatch');
        Route::post('transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('transfers.receive');
        Route::post('transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('transfers.cancel');

        Route::apiResource('adjustments', StockAdjustmentController::class)->only(['index', 'store', 'show']);

        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('valuation', [ReportController::class, 'valuation'])->name('valuation');
            Route::get('low-stock', [ReportController::class, 'lowStock'])->name('low-stock');
            Route::get('movements', [ReportController::class, 'movements'])->name('movements');
            Route::get('sales', [ReportController::class, 'sales'])->name('sales');
            Route::get('service-jobs', [ReportController::class, 'serviceJobs'])->name('service-jobs');
            Route::get('profit-loss', [ReportController::class, 'profitLoss'])->name('profit-loss');
        });

        Route::prefix('accounts')->name('accounts.')->group(function (): void {
            Route::get('money-accounts', [MoneyAccountController::class, 'index'])->name('money-accounts.index');
            Route::post('money-accounts', [MoneyAccountController::class, 'store'])->name('money-accounts.store');
            Route::put('money-accounts/{moneyAccount}', [MoneyAccountController::class, 'update'])->name('money-accounts.update');
            Route::get('money-accounts/{moneyAccount}/entries', [MoneyAccountController::class, 'entries'])->name('money-accounts.entries');
            Route::post('money-accounts/{moneyAccount}/entries', [MoneyAccountController::class, 'adjust'])->name('money-accounts.adjust');
            Route::post('transfers', [MoneyAccountController::class, 'transfer'])->name('transfers.store');

            Route::get('expense-categories', [ExpenseController::class, 'categories'])->name('expense-categories.index');
            Route::post('expense-categories', [ExpenseController::class, 'storeCategory'])->name('expense-categories.store');
            Route::delete('expense-categories/{expenseCategory}', [ExpenseController::class, 'destroyCategory'])->name('expense-categories.destroy');
            Route::apiResource('expenses', ExpenseController::class)->except('show');

            Route::get('receivables', [DueController::class, 'receivables'])->name('receivables.index');
            Route::post('receivables/{type}/{id}/collect', [DueController::class, 'collect'])->whereIn('type', ['sales_order', 'service_job'])->whereNumber('id')->name('receivables.collect');
            Route::get('payables', [DueController::class, 'payables'])->name('payables.index');
            Route::post('payables/{purchaseOrder}/pay', [DueController::class, 'pay'])->name('payables.pay');
            Route::delete('supplier-payments/{supplierPayment}', [DueController::class, 'destroySupplierPayment'])->name('supplier-payments.destroy');
        });
    });
});
