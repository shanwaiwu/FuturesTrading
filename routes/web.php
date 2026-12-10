<?php

use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::view('/login', 'login')->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1');
});

Route::middleware('auth')->group(function (): void {
    Route::view('/', 'terminal')->name('terminal');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');

    Route::prefix('api')->group(function (): void {
        require __DIR__.'/market.php';
        require __DIR__.'/trading.php';
    });
});
