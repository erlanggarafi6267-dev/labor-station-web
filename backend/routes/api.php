<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\RefundController;
use App\Http\Controllers\Api\OrderStatusController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\GrabFoodPayoutController;
use App\Http\Controllers\Api\OwnerDashboardController;
use App\Http\Controllers\Api\OwnerDashboardPreferenceController;
use App\Http\Controllers\Api\ProductCatalogController;
use App\Http\Controllers\Api\ProductManagementController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\UserPermissionController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryValuationController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\StockReceiptController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\StockOpnameController;
use App\Http\Controllers\Api\ProductRecipeController;
use App\Http\Controllers\Api\TransactionInventoryController;
use App\Http\Controllers\Api\TransactionStockUsageController;

/*
|--------------------------------------------------------------------------
| LOGIN
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');


/*
|--------------------------------------------------------------------------
| AUTHENTICATED ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | PURCHASE ORDER MANAGEMENT
    |--------------------------------------------------------------------------
    */

    Route::get('/purchase-orders/lookups', [PurchaseOrderController::class, 'lookups'])
        ->middleware('permission:purchase_order.view');

    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])
        ->middleware('permission:purchase_order.view');

    Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])
        ->middleware('permission:purchase_order.manage');

    Route::get('/purchase-orders/{id}', [PurchaseOrderController::class, 'show'])
        ->middleware('permission:purchase_order.view');

    Route::put('/purchase-orders/{id}', [PurchaseOrderController::class, 'updateDraft'])
        ->middleware('permission:purchase_order.manage');

    Route::patch('/purchase-orders/{id}/approve', [PurchaseOrderController::class, 'approve'])
        ->middleware('permission:purchase_order.approve');

    Route::patch('/purchase-orders/{id}/cancel', [PurchaseOrderController::class, 'cancel'])
        ->middleware('permission:purchase_order.manage');


    /*
    |--------------------------------------------------------------------------
    | SUPPLIER MANAGEMENT
    |--------------------------------------------------------------------------
    */

    Route::get('/suppliers', [SupplierController::class, 'index'])
        ->middleware('permission:supplier.view');

    Route::get('/suppliers/lookup', [SupplierController::class, 'lookup'])
        ->middleware('permission:supplier.view');

    Route::get('/suppliers/{id}', [SupplierController::class, 'show'])
        ->middleware('permission:supplier.view');

    Route::post('/suppliers', [SupplierController::class, 'store'])
        ->middleware('permission:supplier.manage');

    Route::put('/suppliers/{id}', [SupplierController::class, 'update'])
        ->middleware('permission:supplier.manage');

    Route::patch('/suppliers/{id}/status', [SupplierController::class, 'updateStatus'])
        ->middleware('permission:supplier.manage');


    /*
    |--------------------------------------------------------------------------
    | INVENTORY MANAGEMENT
    |--------------------------------------------------------------------------
    */

    Route::prefix('inventory')->group(function () {

        Route::get('/opnames', [StockOpnameController::class, 'index'])
            ->middleware('permission:inventory.view');

        Route::get('/opnames/{id}', [StockOpnameController::class, 'show'])
            ->middleware('permission:inventory.view');

        Route::post('/opnames', [StockOpnameController::class, 'store'])
            ->middleware('permission:inventory.stock.manage');

        Route::post('/opnames/{id}/finalize', [StockOpnameController::class, 'finalize'])
            ->middleware('permission:inventory.stock.manage');

        Route::patch('/opnames/{id}/cancel', [StockOpnameController::class, 'cancel'])
            ->middleware('permission:inventory.stock.manage');

        Route::get('/receipts', [StockReceiptController::class, 'index'])
            ->middleware('permission:inventory.view');

        Route::get('/receipts/{id}', [StockReceiptController::class, 'show'])
            ->middleware('permission:inventory.view');

        Route::post('/receipts', [StockReceiptController::class, 'store'])
            ->middleware('permission:inventory.stock.manage');

        Route::get('/', [InventoryController::class, 'index'])
            ->middleware('permission:inventory.view');

        Route::post('/', [InventoryController::class, 'store'])
            ->middleware('permission:inventory.manage');

        Route::put('/{id}', [InventoryController::class, 'update'])
            ->middleware('permission:inventory.manage');

        Route::patch('/{id}/cost', [InventoryController::class, 'updateCostBasis'])
            ->middleware('role:owner');

        Route::delete('/{id}', [InventoryController::class, 'destroy'])
            ->middleware('permission:inventory.manage');

        Route::post('/{id}/movements', [InventoryController::class, 'move'])
            ->middleware('permission:inventory.stock.manage');

        Route::get('/movements', [InventoryController::class, 'movements'])
            ->middleware('permission:inventory.view');
    });


    /*
    |--------------------------------------------------------------------------
    | AUTHENTICATION
    |--------------------------------------------------------------------------
    */

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/me', [AuthController::class, 'me']);


    /*
    |--------------------------------------------------------------------------
    | PRODUCT CATALOG
    |--------------------------------------------------------------------------
    */

    Route::get('/products', [ProductCatalogController::class, 'index'])
        ->middleware('permission:product.view');


    /*
    |--------------------------------------------------------------------------
    | PRODUCT MANAGEMENT
    |--------------------------------------------------------------------------
    */

    Route::prefix('owner/products')->group(function () {

        Route::get('/', [ProductManagementController::class, 'index'])
            ->middleware('permission:product.view');

        Route::post('/', [ProductManagementController::class, 'store'])
            ->middleware('permission:product.create');

        Route::get('/{id}/recipe', [ProductRecipeController::class, 'show'])
            ->middleware('role:owner');

        Route::put('/{id}/recipe', [ProductRecipeController::class, 'update'])
            ->middleware('role:owner');

        Route::get('/{id}', [ProductManagementController::class, 'show'])
            ->middleware('permission:product.view');

        /*
         * Permission update diperiksa secara granular
         * di dalam ProductManagementController.
         *
         * product.update
         * product.price.update
         * product.status.update
         *
         * Autentikasi tetap diwajibkan oleh auth:sanctum.
         */

        Route::put('/{id}', [ProductManagementController::class, 'update']);

        Route::delete('/{id}', [ProductManagementController::class, 'destroy'])
            ->middleware('permission:product.delete');
    });


    /*
    |--------------------------------------------------------------------------
    | CATEGORY MANAGEMENT
    |--------------------------------------------------------------------------
    */

    Route::prefix('owner/categories')
        ->middleware('permission:category.manage')
        ->group(function () {

            Route::get('/', [CategoryController::class, 'index']);

            Route::post('/', [CategoryController::class, 'store']);

            Route::get('/{id}', [CategoryController::class, 'show']);

            Route::put('/{id}', [CategoryController::class, 'update']);

            Route::delete('/{id}', [CategoryController::class, 'destroy']);
        });


    /*
    |--------------------------------------------------------------------------
    | TRANSACTIONS
    |--------------------------------------------------------------------------
    */

    Route::get('/transactions', [TransactionController::class, 'index'])
        ->middleware('permission:transaction.view');

    Route::post('/transactions', [TransactionController::class, 'store'])
        ->middleware('permission:transaction.create');

    Route::get('/transactions/{id}', [TransactionController::class, 'show'])
        ->middleware('permission:transaction.view');

    Route::get('/transactions/{id}/stock-usage', [TransactionStockUsageController::class, 'show'])
        ->middleware('role:owner');

    Route::post('/transactions/{id}/stock-usage', [TransactionStockUsageController::class, 'store'])
        ->middleware('role:owner');

    Route::get(
        '/transactions/{id}/inventory-suggestions',
        [TransactionInventoryController::class, 'suggestions']
    )->middleware('role:owner');

    Route::post(
        '/transactions/{id}/complete',
        [TransactionInventoryController::class, 'complete']
    )->middleware('role:owner');

    Route::post('/transactions/{id}/payment', [PaymentController::class, 'store'])
        ->middleware('permission:transaction.payment');

    Route::post('/transactions/{id}/refund', [RefundController::class, 'store'])
        ->middleware('permission:transaction.refund');

    Route::patch('/transactions/{id}/status', [OrderStatusController::class, 'update'])
        ->middleware('permission:transaction.status.update');

    Route::post('/transactions/{id}/payout', [GrabFoodPayoutController::class, 'store'])
        ->middleware('role:owner');


    /*
    |--------------------------------------------------------------------------
    | EXPENSES
    |--------------------------------------------------------------------------
    */

    Route::get('/expense-categories', [ExpenseCategoryController::class, 'index'])
        ->middleware('permission:expense.view');

    Route::get('/expenses', [ExpenseController::class, 'index'])
        ->middleware('permission:expense.view');

    Route::post('/expenses', [ExpenseController::class, 'store'])
        ->middleware('permission:expense.create');

    Route::get('/expenses/{id}', [ExpenseController::class, 'show'])
        ->middleware('permission:expense.view');

    Route::put('/expenses/{id}', [ExpenseController::class, 'update'])
        ->middleware('permission:expense.update');

    Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy'])
        ->middleware('permission:expense.delete');


    /*
    |--------------------------------------------------------------------------
    | OWNER ONLY
    |--------------------------------------------------------------------------
    */

    Route::middleware('role:owner')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | OWNER DASHBOARD
        |--------------------------------------------------------------------------
        */

        Route::get('/owner/dashboard', [OwnerDashboardController::class, 'index']);

        Route::get('/owner/inventory/valuation', [InventoryValuationController::class, 'index']);

        Route::get(
            '/owner/dashboard/preferences',
            [OwnerDashboardPreferenceController::class, 'show']
        );

        Route::put(
            '/owner/dashboard/preferences',
            [OwnerDashboardPreferenceController::class, 'update']
        );


        /*
        |--------------------------------------------------------------------------
        | AUDIT LOGS
        |--------------------------------------------------------------------------
        */

        Route::get('/owner/audit-logs', [AuditLogController::class, 'index']);

        Route::get('/owner/audit-logs/{id}', [AuditLogController::class, 'show']);


        /*
        |--------------------------------------------------------------------------
        | USER PERMISSION MANAGEMENT
        |--------------------------------------------------------------------------
        */

        Route::get('/owner/users', [UserPermissionController::class, 'index']);

        Route::get(
            '/owner/users/{userId}/permissions',
            [UserPermissionController::class, 'show']
        );

        Route::put(
            '/owner/users/{userId}/permissions',
            [UserPermissionController::class, 'update']
        );
    });

});