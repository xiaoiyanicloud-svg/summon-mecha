<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\ContextController;
use Webkul\Admin\Http\Controllers\Regional\MarketsController;

Route::get('contexts', ContextController::class)->name('contexts');
Route::get('markets', MarketsController::class)->name('markets');
