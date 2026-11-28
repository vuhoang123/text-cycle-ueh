<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'admin.books' : 'login'));
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:20,1')->name('login.store');
});
Route::post('/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');
Route::get('/api/v1/me', [AuthController::class, 'show'])->middleware('auth')->name('auth.me');
Route::prefix('admin')->name('admin.')->middleware(['auth', RequireAdmin::class])->group(function () {
    Route::get('/books', [AdminController::class, 'books'])->name('books');
    Route::post('/books', [AdminController::class, 'saveBook'])->name('books.store');
    Route::get('/books/{id}', [AdminController::class, 'book'])->whereNumber('id')->name('book');
    Route::put('/books/{id}', [AdminController::class, 'saveBook'])->whereNumber('id')->name('books.update');
    Route::post('/books/{id}/qr', [AdminController::class, 'generateQr'])->whereNumber('id')->name('books.qr');
    Route::get('/books/{id}/print', [AdminController::class, 'printQr'])->whereNumber('id')->name('print');
    Route::get('/books/{id}/image/{kind}', [AdminController::class, 'image'])->whereNumber('id')->name('books.image');
    Route::post('/books/{id}/actions/{action}', [AdminController::class, 'bookAction'])->whereNumber('id')->name('books.action');
    Route::get('/students', [AdminController::class, 'students'])->name('students');
    Route::post('/students', [AdminController::class, 'saveStudent'])->name('students.store');
    Route::put('/students/{id}', [AdminController::class, 'saveStudent'])->whereNumber('id')->name('students.update');
    Route::get('/hubs', [AdminController::class, 'hubs'])->name('hubs');
    Route::post('/hubs', [AdminController::class, 'saveHub'])->name('hubs.store');
    Route::put('/hubs/{id}', [AdminController::class, 'saveHub'])->whereNumber('id')->name('hubs.update');
    Route::get('/reservations', [AdminController::class, 'reservations'])->name('reservations');
    Route::post('/reservations/{id}/cancel', [AdminController::class, 'cancelReservation'])->whereNumber('id')->name('reservations.cancel');
    Route::get('/points', [AdminController::class, 'points'])->name('points');
    Route::post('/points/ratio', [AdminController::class, 'ratio'])->name('points.ratio');
    Route::post('/points/export', [AdminController::class, 'export'])->name('points.export');
    Route::get('/points/exports/{id}', [AdminController::class, 'download'])->whereNumber('id')->name('points.download');
    Route::post('/points/close', [AdminController::class, 'close'])->name('points.close');
});
