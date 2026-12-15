<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ContextController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\ProductController;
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
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('auth.login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::put('auth/profile', [AuthController::class, 'updateProfile'])->name('auth.profile');
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::get('context', ContextController::class)->name('context');

    // Organization-level administration (not scoped to the selected company).
    Route::get('organization', [OrganizationController::class, 'show'])->name('organization.show');
    Route::put('organization', [OrganizationController::class, 'update'])->name('organization.update');
    Route::apiResource('companies', CompanyController::class);
    Route::apiResource('branches', BranchController::class);
    Route::apiResource('users', UserController::class);

    // Everything below is scoped by the X-Company-Id / X-Branch-Id headers.
    Route::middleware('tenant')->group(function (): void {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('branch-directory', [BranchController::class, 'directory'])->name('branches.directory');

        Route::apiResource('categories', CategoryController::class)->except('show');
        Route::apiResource('units', UnitController::class)->except('show');
        Route::get('products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
        Route::apiResource('products', ProductController::class);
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
        });
    });
});
