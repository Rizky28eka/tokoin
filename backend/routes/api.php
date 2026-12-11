<?php

use App\Enums\Role;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BatchController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerDebtController;
use App\Http\Controllers\DeliveryZoneController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\PromoController;
use App\Http\Controllers\PublicCatalogueController;
use App\Http\Controllers\PublicOrderController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\PurchaseSuggestionController;
use App\Http\Controllers\ReceivableController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SaleLookupController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockFlagController;
use App\Http\Controllers\StocktakeController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierDebtController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Tanpa login, hanya baca, dibatasi laju. Semua yang publik ada di sini dan di PublicCatalogueController, tidak bercampur dengan rute berautentikasi.
Route::prefix('public')->middleware('throttle:public')->group(function () {
    Route::get('/catalogue', [PublicCatalogueController::class, 'index']);
    Route::post('/orders', [PublicOrderController::class, 'store'])->middleware('throttle:public-orders');
});

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'device.active'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/settings', [SettingController::class, 'show']);

    Route::post('/sync', [SyncController::class, 'store'])
        ->middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::Cashier->value]));

    Route::middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value]))->group(function () {
        Route::get('/shifts', [ShiftController::class, 'index']);
        Route::get('/shifts/{shift}', [ShiftController::class, 'show']);
    });

    Route::middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::Cashier->value]))->group(function () {
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::get('/customers/{customer}/open-items', [CustomerDebtController::class, 'openItems']);
        Route::post('/customers/{customer}/payments', [CustomerDebtController::class, 'pay']);
    });

    Route::middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value]))->group(function () {
        Route::post('/customers', [CustomerController::class, 'store']);
        Route::patch('/customers/{customer}', [CustomerController::class, 'update']);
        Route::get('/customers/{customer}/ledger', [CustomerController::class, 'ledger']);
        Route::post('/customers/{customer}/credit-refunds', [CustomerDebtController::class, 'refundCredit']);
        Route::get('/receivables', [ReceivableController::class, 'index']);
        Route::get('/reports/overview', [ReportController::class, 'overview']);
        Route::get('/reports/sales', [ReportController::class, 'sales']);
        Route::get('/reports/items', [ReportController::class, 'items']);
        Route::get('/reports/cashiers', [ReportController::class, 'cashiers']);
        Route::get('/reports/dead-stock', [ReportController::class, 'deadStock']);
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);
        Route::post('/orders/{order}/confirm', [OrderStatusController::class, 'confirm']);
        Route::post('/orders/{order}/ready', [OrderStatusController::class, 'ready']);
        Route::post('/orders/{order}/cancel', [OrderStatusController::class, 'cancel']);
        Route::post('/customers/{customer}/reminders', [ReceivableController::class, 'remind']);
    });

    Route::get('/promos', [PromoController::class, 'index'])
        ->middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::Cashier->value]));

    Route::post('/approvals', [ApprovalController::class, 'store'])->middleware('throttle:approval')
        ->middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::Cashier->value]));

    Route::get('/sales/lookup', [SaleLookupController::class, 'show'])
        ->middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::Cashier->value]));

    Route::middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value, Role::StockClerk->value]))->group(function () {
        Route::post('/stock/adjustments', [StockController::class, 'adjust']);
        Route::get('/stock/{item}/movements', [StockController::class, 'movements']);
        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::get('/payables', [SupplierDebtController::class, 'index']);
        Route::get('/suppliers/{supplier}/open-invoices', [SupplierDebtController::class, 'openInvoices']);
        Route::get('/batches', [BatchController::class, 'index']);
        Route::get('/stock-flags', [StockFlagController::class, 'index']);
        Route::get('/purchase-suggestions', [PurchaseSuggestionController::class, 'index']);
        Route::get('/stocktakes', [StocktakeController::class, 'index']);
        Route::post('/stocktakes', [StocktakeController::class, 'store']);
        Route::get('/stocktakes/{stocktake}', [StocktakeController::class, 'show']);
        Route::put('/stocktakes/{stocktake}/counts', [StocktakeController::class, 'counts']);
        Route::post('/stocktakes/{stocktake}/submit', [StocktakeController::class, 'submit']);
        Route::post('/batches/{batch}/write-off', [BatchController::class, 'writeOff']);
        Route::post('/purchases', [PurchaseController::class, 'store']);
    });

    Route::middleware('role:'.implode(',', [Role::Owner->value, Role::Manager->value]))->group(function () {
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update']);
        Route::post('/suppliers/{supplier}/payments', [SupplierDebtController::class, 'pay']);
        Route::get('/suppliers/{supplier}/ledger', [SupplierDebtController::class, 'ledger']);
        Route::post('/purchases/{purchase}/returns', [PurchaseReturnController::class, 'store']);
        Route::post('/stock-flags/{flag}/review', [StockFlagController::class, 'review']);
        Route::get('/purchases', [PurchaseController::class, 'index']);
        Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
    });

    Route::get('/items', [ItemController::class, 'index']);
    Route::get('/items/{item}', [ItemController::class, 'show']);
    Route::get('/{kind}', [LookupController::class, 'index'])->whereIn('kind', ['categories', 'units', 'customer-groups']);

    Route::middleware('role:'.Role::Owner->value)->group(function () {
        Route::put('/settings', [SettingController::class, 'update']);
        Route::post('/customers/{customer}/opening-balance', [CustomerController::class, 'openingBalance']);
        Route::post('/customers/{customer}/write-offs', [CustomerDebtController::class, 'writeOff']);
        Route::post('/stocktakes/{stocktake}/approve', [StocktakeController::class, 'approve']);
        Route::post('/stocktakes/{stocktake}/reject', [StocktakeController::class, 'reject']);

        Route::get('/delivery-zones', [DeliveryZoneController::class, 'index']);
        Route::post('/delivery-zones', [DeliveryZoneController::class, 'store']);
        Route::patch('/delivery-zones/{zone}', [DeliveryZoneController::class, 'update']);
        Route::post('/promos', [PromoController::class, 'store']);
        Route::patch('/promos/{promo}', [PromoController::class, 'update']);

        Route::post('/items/import', [ItemController::class, 'import']);
        Route::post('/items', [ItemController::class, 'store']);
        Route::patch('/items/{item}', [ItemController::class, 'update']);
        Route::post('/{kind}', [LookupController::class, 'store'])->whereIn('kind', ['categories', 'units', 'customer-groups']);

        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::patch('/users/{user}', [UserController::class, 'update']);

        Route::get('/devices', [DeviceController::class, 'index']);
        Route::post('/devices', [DeviceController::class, 'store']);
        Route::post('/devices/{device}/revoke', [DeviceController::class, 'revoke']);

        Route::get('/reports/day-summary', [ReportController::class, 'daySummary']);
        Route::get('/reports/stock-value', [ReportController::class, 'stockValue']);
        Route::get('/audit-logs', [AuditLogController::class, 'index']);
    });
});
