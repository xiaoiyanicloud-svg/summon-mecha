<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\ContextController;

Route::get('contexts', ContextController::class)->name('contexts');
