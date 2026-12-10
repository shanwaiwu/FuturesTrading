<?php

use App\PaperTrading\TradingController;
use Illuminate\Support\Facades\Route;

Route::get('account', [TradingController::class, 'account']);
Route::get('commands/{commandId}', [TradingController::class, 'command']);
Route::post('orders', [TradingController::class, 'submit']);
Route::post('orders/{orderId}/cancel', [TradingController::class, 'cancel'])->whereNumber('orderId');
Route::post('orders/{orderId}/amend', [TradingController::class, 'amend'])->whereNumber('orderId');
