<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\ContextController;
use Webkul\Admin\Http\Controllers\Regional\GrantController;
use Webkul\Admin\Http\Controllers\Regional\MarketsController;

Route::get('contexts', ContextController::class)->name('contexts');
Route::get('markets', MarketsController::class)->name('markets');
Route::get('grants', [GrantController::class, 'index'])->name('grants.index');
Route::put('grants/{ref}', [GrantController::class, 'update'])->whereUuid('ref')->name('grants.update');
Route::post('switch', [GrantController::class, 'issue'])->name('switch');
