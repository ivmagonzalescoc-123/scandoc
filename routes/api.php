<?php

use App\Http\Controllers\Api\Admin;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AvatarController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Middleware\LogStaffActions;
use App\Http\Middleware\RefuseBlocked;
use Illuminate\Support\Facades\Route;

Route::middleware(RefuseBlocked::class)->group(function () {
    Route::post('/auth/register', [RegistrationController::class, 'store'])->middleware('throttle:register');
    Route::post('/auth/register/verify', [RegistrationController::class, 'verify'])->middleware('throttle:verify');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
});

Route::middleware(['auth:sanctum', 'active', 'throttle:api', RefuseBlocked::class])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/me', [ProfileController::class, 'show']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::post('/me/terms', [ProfileController::class, 'acceptTerms']);
    Route::put('/me/password', [PasswordController::class, 'update'])->middleware('throttle:5,1,password');
    Route::get('/me/avatar', [AvatarController::class, 'show']);
    Route::post('/me/avatar', [AvatarController::class, 'store'])->middleware('throttle:10,1,avatar');
    Route::delete('/me/avatar', [AvatarController::class, 'destroy']);

    Route::post('/subscription', [SubscriptionController::class, 'store']);
    Route::delete('/subscription', [SubscriptionController::class, 'destroy']);
    Route::post('/voucher', [VoucherController::class, 'redeem'])->middleware('throttle:10,1');

    Route::prefix('admin')->middleware([LogStaffActions::class, 'role'])->group(function () {
        Route::get('/overview', [Admin\UserController::class, 'overview']);
        Route::get('/users', [Admin\UserController::class, 'index']);
        Route::get('/users/{user}', [Admin\UserController::class, 'show']);
        Route::patch('/users/{user}', [Admin\UserController::class, 'update']);
        Route::post('/users/{user}/password', [Admin\UserController::class, 'resetPassword']);
        Route::patch('/users/{user}/status', [Admin\UserController::class, 'updateStatus']);
        Route::patch('/users/{user}/membership', [Admin\UserController::class, 'updateMembership']);

        Route::get('/subscriptions', [Admin\SubscriptionController::class, 'index']);

        Route::get('/activity', [Admin\ActivityController::class, 'index']);
        Route::get('/activity/summary', [Admin\ActivityController::class, 'summary']);
        Route::get('/activity/{activity}', [Admin\ActivityController::class, 'show'])->whereNumber('activity');
        Route::get('/blocks', [Admin\BlockController::class, 'index']);
        Route::post('/blocks', [Admin\BlockController::class, 'store']);
        Route::delete('/blocks/{block}', [Admin\BlockController::class, 'destroy']);

        Route::get('/vouchers', [Admin\VoucherController::class, 'index']);
        Route::post('/vouchers', [Admin\VoucherController::class, 'store']);
        Route::patch('/vouchers/{voucher}', [Admin\VoucherController::class, 'update']);

        Route::middleware('role:admin')->group(function () {
            Route::post('/users', [Admin\UserController::class, 'store']);
            Route::patch('/users/{user}/role', [Admin\UserController::class, 'updateRole']);
            Route::get('/revenue', [Admin\SubscriptionController::class, 'revenue']);
        });
    });
});
