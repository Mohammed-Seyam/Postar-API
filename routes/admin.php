<?php

use App\Modules\Admin\Audit\AuditLogController;
use App\Modules\Admin\Authentication\AuthController;
use App\Modules\Admin\Billing\PaymentController;
use App\Modules\Admin\Billing\SubscriptionController;
use App\Modules\Admin\Dashboard\DashboardController;
use App\Modules\Admin\Users\UserController;
use Illuminate\Support\Facades\Route;

/*
| Control Center API, served under /api/admin/v1 with the "admin" middleware
| group. Every route outside "auth/" must declare a can:<permission>.
*/

Route::prefix('auth')->controller(AuthController::class)->group(function () {
    Route::get('csrf', 'csrf');
    Route::post('login', 'login');
    Route::post('mfa/setup', 'mfaSetup');
    Route::post('mfa/confirm', 'mfaConfirm');
    Route::post('mfa/verify', 'mfaVerify');
    Route::post('mfa/recovery', 'mfaRecovery');

    Route::middleware('admin.auth')->group(function () {
        Route::get('me', 'me');
        Route::post('logout', 'logout');
        Route::post('revoke-sessions', 'revokeSessions');
    });
});

Route::middleware('admin.auth')->group(function () {
    Route::get('dashboard/overview', [DashboardController::class, 'overview'])->middleware('can:dashboard.view');

    Route::prefix('users')->controller(UserController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:users.view_basic');
        Route::get('{user}', 'show')->middleware('can:users.view_basic');
        Route::get('{user}/subscriptions', 'subscriptions')->middleware('can:subscriptions.view');
        Route::get('{user}/payments', 'payments')->middleware('can:payments.view');
        Route::get('{user}/publishing', 'publishing')->middleware('can:publishing.view');
        Route::get('{user}/activity', 'activity')->middleware('can:users.view');

        Route::middleware('can:users.restrict')->group(function () {
            Route::post('{user}/suspend', 'suspend');
            Route::post('{user}/ban', 'ban');
            Route::post('{user}/reactivate', 'reactivate');
            Route::post('{user}/unban', 'unban');
        });
    });

    Route::controller(SubscriptionController::class)->group(function () {
        Route::middleware('can:subscriptions.view')->group(function () {
            Route::get('subscriptions', 'index');
            Route::get('subscriptions/{subscription}', 'show')->whereNumber('subscription');
        });
        Route::post('subscriptions/{subscription}/cancel', 'cancel')->middleware('can:subscriptions.manage')->whereNumber('subscription');
        Route::middleware('can:subscriptions.grant')->group(function () {
            Route::post('subscriptions/grant', 'grant');
            Route::post('grants/{grant}/extend', 'extend')->whereNumber('grant');
            Route::post('grants/{grant}/revoke', 'revoke')->whereNumber('grant');
        });
    });

    Route::controller(PaymentController::class)->group(function () {
        Route::middleware('can:payments.view')->group(function () {
            Route::get('payments', 'index');
            Route::get('payments/{payment}', 'show')->whereNumber('payment');
            Route::get('reconciliations', 'reconciliations');
        });
        Route::post('payments/reconcile', 'reconcile')->middleware('can:payments.reconcile');
    });

    Route::controller(AuditLogController::class)->middleware('can:audit.view')->group(function () {
        Route::get('audit-logs', 'index');
        Route::get('audit-logs/{id}', 'show')->whereNumber('id');
    });
});
