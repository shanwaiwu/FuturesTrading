<?php

use App\PaperMarket\MarketController;
use Illuminate\Support\Facades\Route;

Route::get('/contracts', [MarketController::class, 'contracts']);
Route::get('/market/{contract}/candles', [MarketController::class, 'candles']);
Route::get('/market/{contract}', [MarketController::class, 'show']);
