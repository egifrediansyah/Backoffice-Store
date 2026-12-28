<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\InboxController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SupplierDepositController;
use App\Http\Controllers\Admin\TransactionController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebhookLogController;
use App\Http\Controllers\Admin\WhatsappGatewayController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('admin.dashboard'));

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::middleware('auth')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])
        ->middleware('permission:dashboard')
        ->name('dashboard');
    Route::get('/live-state', [DashboardController::class, 'liveState'])
        ->name('live-state');

    Route::middleware('permission:transactions.view')->group(function () {
        Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->name('transactions.show');
    });

    Route::middleware('permission:transactions.action')->group(function () {
        Route::post('/transactions/sync-processing', [TransactionController::class, 'syncProcessing'])->name('transactions.sync-processing');
        Route::post('/transactions/{transaction}/confirm-payment', [TransactionController::class, 'confirmPayment'])->name('transactions.confirm-payment');
        Route::post('/transactions/{transaction}/check-status', [TransactionController::class, 'checkStatus'])->name('transactions.check-status');
        Route::post('/transactions/{transaction}/retry', [TransactionController::class, 'retry'])->name('transactions.retry');
        Route::post('/transactions/{transaction}/switch-retry', [TransactionController::class, 'switchAndRetry'])->name('transactions.switch-retry');
        Route::post('/transactions/{transaction}/refund', [TransactionController::class, 'markRefunded'])->name('transactions.refund');
        Route::post('/transactions/{transaction}/send-failure-options', [TransactionController::class, 'sendFailureOptions'])->name('transactions.send-failure-options');
        Route::post('/transactions/{transaction}/resend', [TransactionController::class, 'resendReceipt'])->name('transactions.resend');
    });

    Route::get('/products', [ProductController::class, 'index'])
        ->middleware('permission:products.view')
        ->name('products.index');
    Route::get('/products/vipayment', [ProductController::class, 'vipaymentManager'])
        ->middleware('permission:products.view')
        ->name('products.vipayment');
    Route::get('/products/vipayment/items', [ProductController::class, 'vipaymentItems'])
        ->middleware('permission:products.view')
        ->name('products.vipayment.items');

    Route::middleware('permission:products.manage')->group(function () {
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::post('/products/vipayment/fetch', [ProductController::class, 'fetchVipaymentCatalog'])->name('products.vipayment.fetch');
        Route::post('/products/vipayment/preview', [ProductController::class, 'previewVipaymentSync'])->name('products.vipayment.preview');
        Route::post('/products/vipayment/execute', [ProductController::class, 'executeVipaymentSync'])->name('products.vipayment.execute');
        Route::post('/products/sync-vipayment', [ProductController::class, 'syncVipayment'])->name('products.sync-vipayment');
        Route::post('/products/bulk-action', [ProductController::class, 'bulkAction'])->name('products.bulk-action');
        Route::post('/products/auto-curate', [ProductController::class, 'autoCurate'])->name('products.auto-curate');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
    });

    Route::middleware('permission:reports')->group(function () {
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [ReportController::class, 'exportCsv'])->name('reports.export');
    });

    Route::middleware('permission:deposit')->group(function () {
        Route::get('/deposit', [SupplierDepositController::class, 'index'])->name('deposit.index');
        Route::post('/deposit', [SupplierDepositController::class, 'store'])->name('deposit.store');
        Route::post('/deposit/refresh-balance', [SupplierDepositController::class, 'refreshBalance'])->name('deposit.refresh-balance');
    });

    Route::middleware('permission:whatsapp')->group(function () {
        Route::get('/whatsapp', [WhatsappGatewayController::class, 'index'])->name('whatsapp.index');
        Route::post('/whatsapp/restart', [WhatsappGatewayController::class, 'restart'])->name('whatsapp.restart');
        Route::post('/whatsapp/logout', [WhatsappGatewayController::class, 'logout'])->name('whatsapp.logout');
    });

    Route::middleware('permission:inbox')->group(function () {
        Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::post('/inbox/{phone}/reply', [InboxController::class, 'reply'])->name('inbox.reply');
        Route::post('/inbox/{phone}/toggle-bot', [InboxController::class, 'toggleBot'])->name('inbox.toggle-bot');
    });

    Route::get('/webhooks', [WebhookLogController::class, 'index'])
        ->middleware('permission:webhooks')
        ->name('webhooks.index');

    Route::get('/audit-logs', [ActivityLogController::class, 'index'])
        ->middleware('permission:audit_logs')
        ->name('audit-logs.index');

    Route::middleware('permission:settings')->group(function () {
        Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
        Route::post('/settings', [SettingController::class, 'update'])->name('settings.update');
    });

    Route::middleware('permission:users.manage')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
