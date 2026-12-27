<?php

use App\Livewire\Auth\Login;
use App\Livewire\Dashboard;
use App\Livewire\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
});

Route::middleware('auth')->group(function () {
    Route::get('/', Dashboard::class)->name('dashboard');
    Route::get('/profile', Profile::class)->name('profile');

    // Android app APK (until it is on the Play Store) — any signed-in user, so staff can install it on their phones.
    Route::get('/app/download', function () {
        abort_unless(\App\Support\AndroidApp::info(), 404);

        return Storage::disk(\App\Support\AndroidApp::DISK)->download(\App\Support\AndroidApp::PATH, \App\Support\AndroidApp::fileName(), [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-cache',
        ]);
    })->name('app.download');

    // v2 sales (Advanced mode). Items + customers are back-office; the POS (Phase 15) is open to cashiers too.
    Route::middleware(['advanced', 'can:back-office'])->group(function () {
        Route::get('/items', \App\Livewire\Sales\Items::class)->name('items');
        Route::get('/items/template.csv', fn () => response(\App\Services\ItemImport::template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="items-template.csv"',
        ]))->name('items.template');
        Route::get('/stock', \App\Livewire\Sales\StockPage::class)->name('stock');
        Route::get('/customers', \App\Livewire\Sales\Customers::class)->name('customers');
    });

    // v2 counter — open to cashiers too.
    Route::middleware('advanced')->group(function () {
        Route::get('/pos', \App\Livewire\Sales\Pos::class)->name('pos');
        Route::get('/orders', \App\Livewire\Sales\Orders::class)->name('orders');
        Route::get('/tables', \App\Livewire\Sales\Tables::class)->name('tables');
        Route::get('/orders/{order}', \App\Livewire\Sales\OrderShow::class)->name('orders.show');
        Route::get('/orders/{order}/print', [\App\Http\Controllers\BillController::class, 'receipt'])->name('orders.print');
        Route::get('/orders/{order}/kot', [\App\Http\Controllers\BillController::class, 'kot'])->name('orders.kot');
        Route::get('/orders/{order}/pdf', [\App\Http\Controllers\BillController::class, 'pdf'])->name('orders.pdf');
    });

    // v1 back office — owner + manager only.
    Route::middleware('can:back-office')->group(function () {
    Route::get('/collections', \App\Livewire\Collections::class)->name('collections');
    Route::get('/revenue', \App\Livewire\RevenueLog::class)->name('revenue');
    Route::get('/revenue/export', \App\Http\Controllers\RevenueExportController::class)->name('revenue.export');

    Route::get('/expenses', \App\Livewire\Expenses::class)->name('expenses');
    Route::get('/vendors', \App\Livewire\Vendors::class)->name('vendors');
    Route::get('/vendors/{vendor}', \App\Livewire\VendorKhata::class)->name('vendors.khata');

    // Customer khata (udhaar) — works in Simple and Advanced mode.
    Route::get('/khata', \App\Livewire\Khata\Index::class)->name('khata');
    Route::get('/khata/{customer}', \App\Livewire\Khata\Show::class)->whereNumber('customer')->name('khata.show');
    Route::get('/khata/{customer}/pdf', [\App\Http\Controllers\KhataController::class, 'pdf'])->whereNumber('customer')->name('khata.pdf');
    Route::get('/khata/photo/{entry}', [\App\Http\Controllers\KhataController::class, 'photo'])->whereNumber('entry')->name('khata.photo');

    Route::get('/staff', \App\Livewire\StaffList::class)->name('staff');
    Route::get('/staff/{staff}', \App\Livewire\StaffProfile::class)->name('staff.show');
    Route::get('/attendance', \App\Livewire\AttendanceRegister::class)->name('attendance');

    Route::get('/ledger', \App\Livewire\MasterLedgerPage::class)->name('ledger');
    Route::get('/ledger/export', \App\Http\Controllers\LedgerExportController::class)->name('ledger.export');

    Route::get('/reports', \App\Livewire\Reports::class)->name('reports');
    Route::get('/analytics', \App\Livewire\AnnualSummary::class)->name('analytics');
    // Day-end (Z) report on the receipt printer.
    Route::get('/reports/day-end/print', function (Request $request) {
        abort_unless(\App\Support\Sales::advanced(), 404);
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];

        return view('bills.report-thermal', [
            'report' => \App\Services\SalesReports::dayEnd($d),
            'business' => (string) \App\Models\Setting::get('business_name'),
            'print' => \App\Services\BillView::printSettings(),
        ]);
    })->name('reports.day-end.print');

    Route::get('/backup', \App\Livewire\BackupPage::class)->name('backup');
    Route::get('/settings', \App\Livewire\SettingsPage::class)->name('settings');
    Route::get('/backup/{backup}/download', [\App\Http\Controllers\BackupController::class, 'download'])->name('backup.download');
    Route::get('/backup/connect/{provider}', [\App\Http\Controllers\BackupController::class, 'connect'])
        ->where('provider', 'dropbox|gdrive')->name('backup.connect');
    Route::get('/backup/callback/{provider}', [\App\Http\Controllers\BackupController::class, 'callback'])
        ->where('provider', 'dropbox|gdrive')->name('backup.callback');
    Route::get('/reports/{type}.{format}', \App\Http\Controllers\ReportDownloadController::class)
        ->where(['type' => '[a-z_]+', 'format' => 'pdf|xlsx'])->name('reports.download');

    // Bill photos live on the private disk; only signed-in users can open them.
    Route::get('/expenses/{expense}/bill', function (\App\Models\Expense $expense) {
        $disk = Storage::disk(\App\Models\Expense::BILL_DISK);
        abort_unless($expense->bill_path && $disk->exists($expense->bill_path), 404);

        return $disk->response($expense->bill_path, 'bill-'.$expense->date->format('Y-m-d').'-'.$expense->id.'.'.pathinfo($expense->bill_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    })->name('expenses.bill');
    });

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');
});

// About the developer (public).
Route::view('/developer', 'developer')->name('developer');

// Customer's bill: no login, unguessable token. Works in Simple mode too, so links already sent never break.
Route::get('/b/{token}', [\App\Http\Controllers\BillController::class, 'publicShow'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:60,1', \App\Http\Middleware\NoIndex::class])
    ->name('bill.public');
Route::get('/b/{token}/pdf', [\App\Http\Controllers\BillController::class, 'publicPdf'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:30,1', \App\Http\Middleware\NoIndex::class])
    ->name('bill.public.pdf');

// Customer's khata: no login, unguessable token, optional PIN.
Route::get('/k/{token}', \App\Livewire\Khata\Share::class)
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:60,1', \App\Http\Middleware\NoIndex::class])
    ->name('khata.share');
Route::get('/k/{token}/pdf', [\App\Http\Controllers\KhataController::class, 'publicPdf'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:30,1', \App\Http\Middleware\NoIndex::class])
    ->name('khata.share.pdf');

// Public read-only staff statement — no login. Token is unguessable; optional PIN inside.
Route::get('/s/{token}', \App\Livewire\StaffShare::class)
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:60,1', \App\Http\Middleware\NoIndex::class])
    ->name('staff.share');

/*
 * Serves uploaded public images (avatars, logos, staff photos) straight from storage.
 * Avoids relying on `storage:link`, which can be blocked on shared hosting / Windows.
 */
Route::get('/media/{path}', function (string $path) {
    abort_unless(preg_match('#^(avatars|logos|staff|items)/[A-Za-z0-9._-]+$#', $path), 404);
    abort_unless(Storage::disk('public')->exists($path), 404);

    return Storage::disk('public')->response($path, null, [
        'Cache-Control' => 'public, max-age=604800',
    ]);
})->where('path', '.*')->name('media');
