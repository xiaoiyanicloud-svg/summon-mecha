<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\ContextController;
use Webkul\Admin\Http\Controllers\Regional\ExchangeController;
use Webkul\Admin\Http\Controllers\Regional\GrantController;
use Webkul\Admin\Http\Controllers\Regional\MarketsController;

Route::get('contexts', ContextController::class)->name('contexts');
Route::get('markets', MarketsController::class)->name('markets');
Route::put('markets/{ref}/features', [MarketsController::class, 'update'])->whereUuid('ref')->name('markets.update');
Route::get('grants', [GrantController::class, 'index'])->name('grants.index');
Route::put('grants/{ref}', [GrantController::class, 'update'])->whereUuid('ref')->name('grants.update');
Route::post('switch', [GrantController::class, 'issue'])->name('switch');
Route::get('audits', [ExchangeController::class, 'audits'])->name('audits');
if (app()->bound(\Webkul\Admin\Services\Regional\AdminHttp::class)) {
    // 仅预登录的受控回跳使用对端来源、单次 state 和内部核验，不能影响其他 web 写操作。
    Route::post('switch/accept', [ExchangeController::class, 'accept'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
        ->name('switch.accept');
}
