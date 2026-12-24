<?php

use App\Http\Controllers\Api\Admin;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AvatarController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\VoucherController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
});

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/me', [ProfileController::class, 'show']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::put('/me/password', [PasswordController::class, 'update'])->middleware('throttle:5,1,password');
    Route::get('/me/avatar', [AvatarController::class, 'show']);
    Route::post('/me/avatar', [AvatarController::class, 'store'])->middleware('throttle:10,1,avatar');
    Route::delete('/me/avatar', [AvatarController::class, 'destroy']);

    Route::post('/subscription', [SubscriptionController::class, 'store']);
    Route::delete('/subscription', [SubscriptionController::class, 'destroy']);
    Route::post('/voucher', [VoucherController::class, 'redeem'])->middleware('throttle:10,1');

    Route::prefix('admin')->middleware('role')->group(function () {
        Route::get('/overview', [Admin\UserController::class, 'overview']);
        Route::get('/users', [Admin\UserController::class, 'index']);
        Route::get('/users/{user}', [Admin\UserController::class, 'show']);
        Route::patch('/users/{user}/status', [Admin\UserController::class, 'updateStatus']);
        Route::patch('/users/{user}/membership', [Admin\UserController::class, 'updateMembership']);

        Route::get('/subscriptions', [Admin\SubscriptionController::class, 'index']);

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
