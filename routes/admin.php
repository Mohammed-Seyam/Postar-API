<?php

use App\Modules\Admin\Audit\AuditLogController;
use App\Modules\Admin\Authentication\AuthController;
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
    Route::controller(AuditLogController::class)->middleware('can:audit.view')->group(function () {
        Route::get('audit-logs', 'index');
        Route::get('audit-logs/{id}', 'show')->whereNumber('id');
    });
});
