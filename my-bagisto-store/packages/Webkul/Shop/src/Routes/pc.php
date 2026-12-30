<?php

use Illuminate\Support\Facades\Route;
use Webkul\Shop\Http\Controllers\Pc\SkillPackageController;
use Webkul\Shop\Http\Controllers\Pc\SkillAccessController;
use Webkul\Shop\Http\Controllers\Pc\ProjectOrderController;
use Webkul\Shop\Http\Controllers\Pc\ProjectQuoteController;
use Webkul\Shop\Http\Controllers\Pc\OrderClaimController;
use Webkul\Shop\Http\Controllers\Pc\OrderPaymentController;
use Webkul\Shop\Http\Controllers\Pc\CancelOrderController;
use Webkul\Shop\Http\Controllers\Pc\CheckoutController;
use Webkul\Shop\Http\Controllers\Pc\AdvisorController;
use Webkul\Shop\Http\Controllers\Pc\ConversionController;
use Webkul\Shop\Http\Controllers\Pc\ProofController;
use Webkul\Shop\Http\Controllers\Pc\InquiryController;
use Webkul\Shop\Http\Controllers\Pc\CustomerController;
use Webkul\Shop\Http\Controllers\Pc\AccountController;
use Webkul\Shop\Http\Controllers\Pc\CatalogController;
use Webkul\Shop\Http\Controllers\Pc\ContextController;
use Webkul\Shop\Http\Controllers\Pc\SupplyController;
use Webkul\Shop\Http\Middleware\PcBoundary;
use Webkul\Shop\Http\Middleware\PcSession;

// 仅在已通过区域启动检查的专用进程中挂载，不继承手机端 api/* 例外。
Route::prefix('pc-api/v1')->name('region.pc.')->middleware(PcBoundary::class)->group(function () {
    Route::get('markets', [ContextController::class, 'markets'])->name('markets');
    Route::prefix('{market}')->where(['market' => '[a-z][a-z0-9-]{1,31}'])->group(function () {
        Route::get('service-areas', [ContextController::class, 'areas'])->name('areas');
        Route::get('categories/tree', [CatalogController::class, 'read'])->name('categories');
        Route::get('brands', [CatalogController::class, 'read'])->name('brands');
        Route::get('products', [CatalogController::class, 'read'])->name('products');
        Route::get('products/{ref}', [CatalogController::class, 'read'])->whereUuid('ref')->name('detail');
        Route::get('products/{ref}/related', [CatalogController::class, 'read'])->whereUuid('ref')->name('related');
        Route::get('offerings/{ref}', [SupplyController::class, 'show'])->whereUuid('ref')->name('offerings');
        Route::middleware(PcSession::class)->group(function () {
            Route::get('entitlements/{ref}/downloads/{download}', [SkillPackageController::class, 'download'])
                ->whereUuid('ref')->whereUuid('download')->name('entitlements.download');
            Route::get('entitlements/{ref}', [SkillPackageController::class, 'details'])->whereUuid('ref')->name('entitlements.show');
            Route::post('entitlements/{ref}/risk-acknowledgments', [SkillPackageController::class, 'acknowledge'])->whereUuid('ref')->name('entitlements.acknowledge');
            Route::post('entitlements/{ref}/delivery', [SkillPackageController::class, 'delivery'])->whereUuid('ref')->name('entitlements.delivery');
            Route::post('entitlements/{ref}/installation-report', [SkillPackageController::class, 'report'])->whereUuid('ref')->name('entitlements.report');
            Route::get('skills/{ref}/eligibility', [SkillAccessController::class, 'handle'])->whereUuid('ref')->name('skills.eligibility');
            Route::post('quotes/{ref}/convert', [ProjectOrderController::class, 'convert'])->whereUuid('ref')->name('quotes.convert');
            Route::get('projects/{ref}', [ProjectOrderController::class, 'show'])->whereUuid('ref')->name('projects.show');
            Route::get('requests', [ProjectQuoteController::class, 'index'])->name('requests.index');
            Route::get('requests/{ref}', [ProjectQuoteController::class, 'show'])->whereUuid('ref')->name('requests.show');
            Route::get('quotes/{ref}', [ProjectQuoteController::class, 'quote'])->whereUuid('ref')->name('quotes.show');
            Route::post('requests/{ref}/supplements', [ProjectQuoteController::class, 'supplement'])->whereUuid('ref')->name('quotes.supplement');
            Route::post('quotes/{ref}/accept', [ProjectQuoteController::class, 'accept'])->whereUuid('ref')->name('quotes.accept');
            Route::post('quotes/{ref}/reject', [ProjectQuoteController::class, 'reject'])->whereUuid('ref')->name('quotes.reject');
            Route::post('orders/{ref}/after-sales', [OrderClaimController::class, 'store'])->whereUuid('ref')->name('orders.claims.store');
            Route::get('after-sales/{ref}', [OrderClaimController::class, 'show'])->whereUuid('ref')->name('orders.claims.show');
            Route::post('orders/{ref}/payment-attempts', [OrderPaymentController::class, 'start'])->whereUuid('ref')->name('orders.payments.start');
            Route::post('orders/{ref}/corporate-notices', [OrderPaymentController::class, 'notice'])->whereUuid('ref')->name('orders.corporate.notice');
            Route::get('orders/{ref}/payment-attempts/{attempt}', [OrderPaymentController::class, 'query'])->whereUuid('ref')->whereUuid('attempt')->name('orders.payments.query');
            Route::post('orders/{ref}/cancel', [CancelOrderController::class, 'handle'])->whereUuid('ref')->name('orders.cancel');
            Route::post('orders', [CheckoutController::class, 'store'])->name('orders.store');
            Route::post('orders/preview', [CheckoutController::class, 'preview'])->name('orders.preview');
            Route::post('advisor/events', [AdvisorController::class, 'events'])->name('advisor.events');
            Route::post('advisor/turn', [AdvisorController::class, 'handle'])->name('advisor.turn');
            Route::get('advisor/sessions/{ref}', [AdvisorController::class, 'handle'])->whereUuid('ref')->name('advisor.read');
            Route::post('inquiries/{ref}/claim-intent', [ConversionController::class, 'handle'])->whereUuid('ref')->name('inquiries.prepare');
            Route::post('inquiries/{ref}/claim', [ConversionController::class, 'handle'])->whereUuid('ref')->name('inquiries.claim');
            Route::post('inquiries/{ref}/convert', [ConversionController::class, 'handle'])->whereUuid('ref')->name('inquiries.convert');
            Route::post('requests', [ConversionController::class, 'handle'])->name('requests.store');
            Route::post('attachments', [ProofController::class, 'upload'])->name('proofs.create');
            Route::get('attachments/{ref}', [ProofController::class, 'read'])->whereUuid('ref')->name('proofs.read');
            Route::get('inquiries', [InquiryController::class, 'handle'])->name('inquiries.index');
            Route::get('inquiries/{ref}', [InquiryController::class, 'handle'])->whereUuid('ref')->name('inquiries.show');
            Route::post('inquiries', [InquiryController::class, 'handle'])->name('inquiries.accept');
            Route::get('me', [CustomerController::class, 'handle'])->name('me');
            Route::get('me/addresses', [CustomerController::class, 'handle'])->name('addresses');
            Route::post('me/addresses', [CustomerController::class, 'handle'])->name('address.add');
            Route::put('me/addresses/{ref}', [CustomerController::class, 'handle'])->whereUuid('ref')->name('address.update');
            Route::get('me/assets', [CustomerController::class, 'handle'])->name('assets');
            Route::post('me/favorites', [CustomerController::class, 'handle'])->name('favorite.add');
            Route::delete('me/favorites/{ref}', [CustomerController::class, 'handle'])->whereUuid('ref')->name('favorite.remove');
            Route::get('orders', [CustomerController::class, 'handle'])->name('orders.index');
            Route::get('orders/{ref}', [CustomerController::class, 'handle'])->whereUuid('ref')->name('orders.show');
            Route::post('auth/login', [AccountController::class, 'handle'])->name('login');
            Route::post('auth/register', [AccountController::class, 'handle'])->name('register');
            Route::post('auth/logout', [AccountController::class, 'handle'])->name('logout');
            Route::post('auth/password-reset', [AccountController::class, 'handle'])->name('reset');
            Route::post('auth/link', [AccountController::class, 'handle'])->name('link');
            Route::post('availability', [SupplyController::class, 'check'])->name('availability');
            Route::get('context', [ContextController::class, 'context'])->name('context');
        });
    });
});
