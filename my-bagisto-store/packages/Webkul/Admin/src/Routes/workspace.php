<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\WorkspaceController;

Route::get('login', [WorkspaceController::class, 'login'])->name('login');
Route::post('login', [WorkspaceController::class, 'authenticate'])->middleware('throttle:8,1')->name('authenticate');
Route::post('logout', [WorkspaceController::class, 'logout'])->name('logout');
Route::get('dashboard', [WorkspaceController::class, 'home'])->name('home');
