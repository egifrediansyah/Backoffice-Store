<?php

use App\Http\Controllers\Api\BaileysWebhookController;
use App\Http\Controllers\Api\FintarSandboxWebhookController;
use App\Http\Controllers\Api\QrisMutationWebhookController;
use App\Http\Controllers\Api\StarSenderWebhookController;
use App\Http\Controllers\Api\TripayCallbackController;
use App\Http\Controllers\Api\V1\Backoffice\AuthController;
use App\Http\Controllers\Api\V1\Backoffice\DashboardController;
use App\Http\Controllers\Api\V1\Backoffice\InboxController;
use App\Http\Controllers\Api\V1\Backoffice\ManagementController;
use App\Http\Controllers\Api\V1\Backoffice\ProductController;
use App\Http\Controllers\Api\V1\Backoffice\TransactionController;
use App\Http\Controllers\Api\VipaymentCallbackController;
use Illuminate\Support\Facades\Route;

Route::prefix('webhooks')->group(function () {
    Route::post('/starsender', [StarSenderWebhookController::class, 'handle']);
    Route::post('/baileys', [BaileysWebhookController::class, 'handle']);
    Route::post('/tripay', [TripayCallbackController::class, 'handle']);
    Route::post('/fintar-sandbox', FintarSandboxWebhookController::class);
    Route::post('/vipayment', [VipaymentCallbackController::class, 'handle']);
    Route::post('/qris-mutation', [QrisMutationWebhookController::class, 'handle']);
});

Route::prefix('v1/backoffice')->name('api.v1.backoffice.')->group(function () {
    Route::get('/app-version', [ManagementController::class, 'appVersion'])->name('app-version');
    Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->middleware('permission:dashboard')
            ->name('dashboard');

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
            Route::post('/transactions/{transaction}/refund-instructions', [TransactionController::class, 'sendRefundInstructions'])->name('transactions.refund-instructions');
            Route::post('/transactions/{transaction}/refund', [TransactionController::class, 'markRefunded'])->name('transactions.refund');
            Route::post('/transactions/{transaction}/resend', [TransactionController::class, 'resendReceipt'])->name('transactions.resend');
        });

        Route::middleware('permission:inbox')->group(function () {
            Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
            Route::get('/inbox/{phone}', [InboxController::class, 'show'])->name('inbox.show');
            Route::post('/inbox/{phone}/reply', [InboxController::class, 'reply'])->name('inbox.reply');
            Route::post('/inbox/{phone}/toggle-bot', [InboxController::class, 'toggleBot'])->name('inbox.toggle-bot');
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
            Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
            Route::post('/products/bulk-action', [ProductController::class, 'bulkAction'])->name('products.bulk-action');
            Route::post('/products/vipayment/fetch', [ProductController::class, 'fetchVipaymentCatalog'])->name('products.vipayment.fetch');
            Route::post('/products/vipayment/preview', [ProductController::class, 'previewVipaymentSync'])->name('products.vipayment.preview');
            Route::post('/products/vipayment/execute', [ProductController::class, 'executeVipaymentSync'])->name('products.vipayment.execute');
            Route::post('/products/sync-vipayment', [ProductController::class, 'syncVipayment'])->name('products.sync-vipayment');
            Route::post('/products/auto-curate', [ProductController::class, 'autoCurate'])->name('products.auto-curate');
        });

        Route::get('/reports', [ManagementController::class, 'reports'])
            ->middleware('permission:reports')
            ->name('reports.index');

        Route::middleware('permission:deposit')->group(function () {
            Route::get('/deposit', [ManagementController::class, 'deposit'])->name('deposit.index');
            Route::post('/deposit', [ManagementController::class, 'createDeposit'])->name('deposit.store');
        });

        Route::middleware('permission:whatsapp')->group(function () {
            Route::get('/whatsapp', [ManagementController::class, 'whatsappStatus'])->name('whatsapp.index');
            Route::post('/whatsapp/restart', [ManagementController::class, 'whatsappRestart'])->name('whatsapp.restart');
            Route::post('/whatsapp/logout', [ManagementController::class, 'whatsappLogout'])->name('whatsapp.logout');
        });

        Route::get('/audit-logs', [ManagementController::class, 'auditLogs'])
            ->middleware('permission:audit_logs')
            ->name('audit-logs.index');

        Route::get('/webhooks', [ManagementController::class, 'webhooks'])
            ->middleware('permission:webhooks')
            ->name('webhooks.index');

        Route::get('/notifications', [ManagementController::class, 'notifications'])
            ->name('notifications.index');

        Route::middleware('permission:settings')->group(function () {
            Route::get('/settings', [ManagementController::class, 'settings'])->name('settings.index');
            Route::put('/settings', [ManagementController::class, 'updateSettings'])->name('settings.update');
        });

        Route::middleware('permission:users.manage')->group(function () {
            Route::get('/users', [ManagementController::class, 'users'])->name('users.index');
            Route::post('/users', [ManagementController::class, 'storeUser'])->name('users.store');
            Route::put('/users/{user}', [ManagementController::class, 'updateUser'])->name('users.update');
            Route::delete('/users/{user}', [ManagementController::class, 'destroyUser'])->name('users.destroy');
        });
    });
});
