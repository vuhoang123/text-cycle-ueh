<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\MobileController;
use App\Http\Middleware\RequireActiveUser;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('books', [MobileController::class, 'books']);
    Route::get('books/{id}', [MobileController::class, 'book'])->whereNumber('id');
    Route::get('books/{id}/images/{kind}', [MobileController::class, 'image'])->whereNumber('id')->name('api.books.image');
    Route::get('locations', [MobileController::class, 'locations']);
    Route::post('auth/otp', [MobileAuthController::class, 'send'])->middleware('throttle:10,1');
    Route::post('auth/identify', [MobileAuthController::class, 'identify'])->middleware('throttle:20,1');
    Route::post('auth/verify', [MobileAuthController::class, 'verify'])->middleware('throttle:30,1');
    Route::post('auth/admin-login', [MobileAuthController::class, 'admin'])->middleware('throttle:20,1');

    Route::middleware(['auth:sanctum', RequireActiveUser::class])->group(function (): void {
        Route::get('auth/me', [MobileAuthController::class, 'me']);
        Route::post('auth/logout', [MobileAuthController::class, 'logout']);
        Route::get('profile', [MobileController::class, 'profile']);
        Route::post('contributions', [MobileController::class, 'contribute']);
        Route::post('contributions/{id}', [MobileController::class, 'contribute'])->whereNumber('id');
        Route::post('books/{id}/reservations', [MobileController::class, 'reserve'])->whereNumber('id');
        Route::post('reservations/{id}/cancel', [MobileController::class, 'cancel'])->whereNumber('id');
        Route::post('books/{id}/lending', [MobileController::class, 'lending'])->whereNumber('id');
        Route::post('receipts/preview', [MobileController::class, 'preview']);
        Route::post('receipts/{id}/confirm', [MobileController::class, 'receive'])->whereNumber('id');

        Route::prefix('admin')->middleware(RequireAdmin::class)->group(function (): void {
            Route::get('books', [MobileController::class, 'books'])->name('api.admin.books');
            Route::get('lookup', [MobileController::class, 'lookup']);
            Route::get('students/{id}', [MobileController::class, 'studentDetails'])->whereNumber('id');
            Route::get('{section}', [MobileController::class, 'adminData'])->whereIn('section', ['students', 'hubs', 'reservations']);
            Route::post('books', [AdminController::class, 'saveBook']);
            Route::post('books/{id}', [AdminController::class, 'saveBook'])->whereNumber('id');
            Route::post('books/{id}/actions/{action}', [AdminController::class, 'bookAction'])->whereNumber('id');
            Route::post('books/{id}/qr', [AdminController::class, 'generateQr'])->whereNumber('id');
            Route::get('books/{id}/qr', [MobileController::class, 'qr'])->whereNumber('id');
            Route::post('students', [AdminController::class, 'saveStudent']);
            Route::put('students/{id}', [AdminController::class, 'saveStudent'])->whereNumber('id');
            Route::post('hubs', [AdminController::class, 'saveHub']);
            Route::put('hubs/{id}', [AdminController::class, 'saveHub'])->whereNumber('id');
            Route::post('reservations/{id}/cancel', [AdminController::class, 'cancelReservation'])->whereNumber('id');
        });
    });
});
