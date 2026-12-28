<?php

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CollectionController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\InsightsController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\ReportDownloadController;
use Illuminate\Support\Facades\Route;

/*
 * REST API for the Android app — /api/v1/…  Authenticate with `Authorization: Bearer <token>` from /auth/login.
 * Full reference: docs/API.md
 */
Route::prefix('v1')->name('api.')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:240,1'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/meta', [AuthController::class, 'metaEndpoint']);

        // v2 sales (Advanced mode) — cashiers too. 404 in Simple mode.
        Route::middleware('advanced')->prefix('sales')->name('sales.')->controller(\App\Http\Controllers\Api\SalesController::class)->group(function () {
            Route::get('/catalog', 'catalog')->name('catalog');
            Route::get('/customers/lookup', 'lookupCustomer')->name('customers.lookup');
            Route::get('/tables', 'tables')->name('tables');
            Route::get('/orders', 'index')->name('orders.index');
            Route::post('/orders', 'store')->name('orders.store');
            Route::get('/orders/{order}', 'show')->name('orders.show');
            Route::put('/orders/{order}', 'update')->name('orders.update');
            Route::post('/orders/{order}/kot', 'kot')->name('orders.kot');
            Route::post('/orders/{order}/stage', 'stage')->name('orders.stage');
            Route::post('/orders/{order}/move', 'move')->name('orders.move');
            Route::post('/orders/{order}/cancel', 'cancel')->name('orders.cancel');
            Route::get('/orders/{order}/print', 'printLines')->name('orders.print');
            Route::get('/orders/{order}/pdf', 'pdf')->name('orders.pdf');
            Route::get('/day-end', 'dayEnd')->name('day-end');
        });

        // v1 back office — owner + manager only (cashiers use the sales endpoints).
        Route::middleware('can:back-office')->group(function () {
        Route::get('/dashboard', DashboardController::class);

        // Sales
        Route::get('/collections', [CollectionController::class, 'index']);
        Route::post('/collections', [CollectionController::class, 'store']);
        Route::put('/collections/{collection}', [CollectionController::class, 'update']);
        Route::delete('/collections/{collection}', [CollectionController::class, 'destroy']);

        // Expenses (use POST + _method=PUT when sending a bill photo as multipart)
        Route::get('/expense-categories', [ExpenseController::class, 'categories']);
        Route::post('/expense-categories', [ExpenseController::class, 'storeCategory']);
        Route::put('/expense-categories/{category}', [ExpenseController::class, 'updateCategory']);
        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
        Route::get('/expenses/{expense}', [ExpenseController::class, 'show']);
        Route::put('/expenses/{expense}', [ExpenseController::class, 'update']);
        Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);
        Route::post('/expenses/{expense}/mark-paid', [ExpenseController::class, 'markPaid']);
        Route::get('/expenses/{expense}/bill', [ExpenseController::class, 'bill'])->name('expenses.bill');

        // Vendors + khata
        Route::get('/vendors', [VendorController::class, 'index']);
        Route::post('/vendors', [VendorController::class, 'store']);
        Route::get('/vendors/{vendor}', [VendorController::class, 'show']);
        Route::put('/vendors/{vendor}', [VendorController::class, 'update']);
        Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy']);
        Route::get('/vendors/{vendor}/statement', [VendorController::class, 'statement']);
        Route::post('/vendors/{vendor}/payments', [VendorController::class, 'storePayment']);
        Route::put('/vendor-payments/{payment}', [VendorController::class, 'updatePayment']);
        Route::delete('/vendor-payments/{payment}', [VendorController::class, 'destroyPayment']);

        // Customer khata (Simple and Advanced mode)
        Route::controller(\App\Http\Controllers\Api\KhataController::class)->prefix('khata')->name('khata.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/customers', 'storeCustomer')->name('customers');
            Route::get('/entries/{entry}/message', 'entryMessage')->name('message');
            Route::get('/entries/{entry}/photo', 'photo')->name('photo');
            Route::put('/entries/{entry}', 'update')->name('update');
            Route::delete('/entries/{entry}', 'destroy')->name('destroy');
            Route::get('/{customer}', 'show')->whereNumber('customer')->name('show');
            Route::put('/{customer}', 'updateCustomer')->whereNumber('customer')->name('customers.update');
            Route::delete('/{customer}', 'destroyCustomer')->whereNumber('customer')->name('customers.destroy');
            Route::get('/{customer}/pdf', 'pdf')->whereNumber('customer')->name('pdf');
            Route::post('/{customer}/entries', 'store')->whereNumber('customer')->name('store');
            Route::post('/{customer}/reminded', 'reminded')->whereNumber('customer')->name('reminded');
            Route::post('/{customer}/share', 'share')->whereNumber('customer')->name('share');
        });

        // Staff
        Route::get('/staff', [StaffController::class, 'index']);
        Route::post('/staff', [StaffController::class, 'store']);
        Route::get('/staff/{staff}', [StaffController::class, 'show']);
        Route::put('/staff/{staff}', [StaffController::class, 'update']);
        Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
        Route::get('/staff/{staff}/ledger', [StaffController::class, 'ledger']);
        Route::get('/staff/{staff}/attendance', [StaffController::class, 'attendance']);
        Route::get('/staff/{staff}/payments', [StaffController::class, 'payments']);
        Route::post('/staff/{staff}/payments', [StaffController::class, 'storePayment']);
        Route::put('/staff-payments/{payment}', [StaffController::class, 'updatePayment']);
        Route::delete('/staff-payments/{payment}', [StaffController::class, 'destroyPayment']);
        Route::post('/staff/{staff}/share', [StaffController::class, 'share']);
        Route::delete('/staff/{staff}/share', [StaffController::class, 'unshare']);

        // Attendance register
        Route::get('/attendance', [AttendanceController::class, 'day']);
        Route::get('/attendance/month', [AttendanceController::class, 'month']);
        Route::put('/attendance', [AttendanceController::class, 'set']);
        Route::post('/attendance/mark-all', [AttendanceController::class, 'markAll']);

        // Insights
        Route::get('/revenue', \App\Http\Controllers\Api\RevenueController::class);
        Route::get('/revenue/export', \App\Http\Controllers\RevenueExportController::class)->name('revenue.export');
        Route::get('/ledger', [InsightsController::class, 'ledger']);
        Route::get('/reports/{type}', [InsightsController::class, 'report'])->where('type', '[a-z_]+');
        Route::get('/reports/{type}.{format}', ReportDownloadController::class)
            ->where(['type' => '[a-z_]+', 'format' => 'pdf|xlsx'])->name('reports.download');
        Route::get('/analytics', [InsightsController::class, 'analytics']);
        Route::get('/backups', [InsightsController::class, 'backups']);
        Route::post('/backups', [InsightsController::class, 'backupNow']);
        });
    });
});
