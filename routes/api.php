<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\FarmController;
use App\Http\Controllers\Api\ImplementController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OwnerTractorController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\TractorDiscoveryController;
use Illuminate\Support\Facades\Route;

// Public auth
Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
});

// Public catalog + discovery
Route::get('services', [ServiceController::class, 'index']);
Route::get('services/{service}', [ServiceController::class, 'show']);
Route::get('implements', [ImplementController::class, 'index']);
Route::get('tractors', [TractorDiscoveryController::class, 'index']);
Route::get('tractors/{tractor}', [TractorDiscoveryController::class, 'show']);

// Authenticated routes
Route::middleware('auth:sanctum')->group(function () {
    // Auth
    Route::prefix('auth')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });

    // Farms (farmer-owned)
    Route::apiResource('farms', FarmController::class);

    // Bookings (lifecycle endpoints scoped by policy)
    Route::get('bookings', [BookingController::class, 'index']);
    Route::post('bookings', [BookingController::class, 'store']);
    Route::get('bookings/{booking}', [BookingController::class, 'show']);
    Route::patch('bookings/{booking}/cancel', [BookingController::class, 'cancel']);
    Route::patch('bookings/{booking}/accept', [BookingController::class, 'accept']);
    Route::patch('bookings/{booking}/decline', [BookingController::class, 'decline']);
    Route::patch('bookings/{booking}/start', [BookingController::class, 'start']);
    Route::patch('bookings/{booking}/complete', [BookingController::class, 'complete']);
    Route::post('bookings/{booking}/review', [BookingController::class, 'review']);
    Route::post('bookings/{booking}/payments', [PaymentController::class, 'storeForBooking']);

    // Payments
    Route::get('payments/{payment}', [PaymentController::class, 'show']);
    Route::post('payments/{payment}/refund', [PaymentController::class, 'refund']);

    // Owner fleet
    Route::prefix('owner')->group(function () {
        Route::apiResource('tractors', OwnerTractorController::class);
    });

    // Messaging
    Route::get('conversations', [ConversationController::class, 'index']);
    Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
    Route::get('conversations/{conversation}/messages', [ConversationController::class, 'messages']);
    Route::post('conversations/{conversation}/messages', [ConversationController::class, 'sendMessage']);
    Route::patch('conversations/{conversation}/read', [ConversationController::class, 'markRead']);

    // Notifications
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('device-tokens', [NotificationController::class, 'storeDeviceToken']);
    Route::delete('device-tokens/{id}', [NotificationController::class, 'deleteDeviceToken']);

    // Admin
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('users', [AdminController::class, 'users']);
        Route::patch('users/{user}/suspend', [AdminController::class, 'suspendUser']);
        Route::patch('users/{user}/reactivate', [AdminController::class, 'reactivateUser']);
        Route::get('bookings', [AdminController::class, 'bookings']);
        Route::get('payments', [AdminController::class, 'payments']);
        Route::get('stats', [AdminController::class, 'stats']);
    });
});
