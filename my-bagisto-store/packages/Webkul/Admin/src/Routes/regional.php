<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Regional\ContextController;
use Webkul\Admin\Http\Controllers\Regional\ExchangeController;
use Webkul\Admin\Http\Controllers\Regional\ExportController;
use Webkul\Admin\Http\Controllers\Regional\GrantController;
use Webkul\Admin\Http\Controllers\Regional\MasterController;
use Webkul\Admin\Http\Controllers\Regional\PartnerController;
use Webkul\Admin\Http\Controllers\Regional\ListingController;
use Webkul\Admin\Http\Controllers\Regional\ResourceController;
use Webkul\Admin\Http\Controllers\Regional\CustomerController;
use Webkul\Admin\Http\Controllers\Regional\InquiryController;
use Webkul\Admin\Http\Controllers\Regional\PartnerApplicationController;
use Webkul\Admin\Http\Controllers\Regional\AdvisorKnowledgeController;
use Webkul\Admin\Http\Controllers\Regional\AdvisorPolicyController;
use Webkul\Admin\Http\Controllers\Regional\RegionalOrderController;
use Webkul\Admin\Http\Controllers\Regional\FinanceController;
use Webkul\Admin\Http\Controllers\Regional\InternationalClaimController;
use Webkul\Admin\Http\Controllers\Regional\RefundController;
use Webkul\Admin\Http\Controllers\Regional\FulfillmentController;
use Webkul\Admin\Http\Controllers\Regional\MarketsController;

Route::get('contexts', ContextController::class)->name('contexts');
Route::get('markets', MarketsController::class)->name('markets');
Route::put('markets/{ref}/features', [MarketsController::class, 'update'])->whereUuid('ref')->name('markets.update');
Route::get('grants', [GrantController::class, 'index'])->name('grants.index');
Route::put('grants/{ref}', [GrantController::class, 'update'])->whereUuid('ref')->name('grants.update');
Route::post('switch', [GrantController::class, 'issue'])->name('switch');
Route::get('masters', [MasterController::class, 'index'])->name('masters.index');
Route::get('masters/{ref}', [MasterController::class, 'show'])->whereUuid('ref')->name('masters.show');
Route::post('masters/{ref}/publish', [MasterController::class, 'publish'])->whereUuid('ref')->name('masters.publish');
Route::post('masters/{ref}/withdraw', [MasterController::class, 'withdraw'])->whereUuid('ref')->name('masters.withdraw');
Route::get('partners', [PartnerController::class, 'index'])->name('partners.index');
Route::get('partners/{ref}', [PartnerController::class, 'show'])->whereUuid('ref')->name('partners.show');
Route::post('partners', [PartnerController::class, 'create'])->name('partners.create');
Route::post('partners/{ref}/review', [PartnerController::class, 'review'])->whereUuid('ref')->name('partners.review');
Route::put('partners/{ref}/capabilities', [PartnerController::class, 'capability'])->whereUuid('ref')->name('partners.capability');
Route::get('listings', [ListingController::class, 'index'])->name('listings.index');
Route::post('listings', [ListingController::class, 'create'])->name('listings.create');
Route::post('listings/{ref}/publish', [ListingController::class, 'publish'])->whereUuid('ref')->name('listings.publish');
Route::post('listings/{ref}/withdraw', [ListingController::class, 'withdraw'])->whereUuid('ref')->name('listings.withdraw');
Route::get('offers', [ListingController::class, 'offers'])->name('offers.index');
Route::post('offers', [ListingController::class, 'attach'])->name('offers.create');
Route::post('offers/{ref}/prices', [ListingController::class, 'prices'])->whereUuid('ref')->name('offers.prices');
Route::get('resources', [ResourceController::class, 'index'])->name('resources.index');
Route::post('resources/{ref}/pause', [ResourceController::class, 'pause'])->whereUuid('ref')->name('resources.pause');
Route::get('customers', [CustomerController::class, 'read'])->name('customers.index');
Route::get('customers/{ref}', [CustomerController::class, 'read'])->whereUuid('ref')->name('customers.show');
Route::get('inquiries', [InquiryController::class, 'read'])->name('inquiries.index');
Route::get('inquiries/{ref}', [InquiryController::class, 'read'])->whereUuid('ref')->name('inquiries.show');
Route::post('inquiries/{ref}/followups', [InquiryController::class, 'follow'])->whereUuid('ref')->name('inquiries.follow');
Route::get('partner-applications', [PartnerApplicationController::class, 'read'])->name('cooperations.index');
Route::get('partner-applications/{ref}', [PartnerApplicationController::class, 'read'])->whereUuid('ref')->name('cooperations.show');
Route::post('partner-applications/{ref}/review', [PartnerApplicationController::class, 'review'])->whereUuid('ref')->name('cooperations.review');
Route::get('advisor/knowledge', [AdvisorKnowledgeController::class, 'read'])->name('advisor.knowledge');
Route::get('advisor/knowledge/{ref}', [AdvisorKnowledgeController::class, 'read'])->whereUuid('ref')->name('advisor.knowledge.show');
Route::post('advisor/knowledge/drafts', [AdvisorKnowledgeController::class, 'draft'])->name('advisor.draft');
Route::post('advisor/knowledge/publish', [AdvisorKnowledgeController::class, 'publish'])->name('advisor.publish');
Route::post('advisor/knowledge/{ref}/withdraw', [AdvisorKnowledgeController::class, 'withdraw'])->whereUuid('ref')->name('advisor.withdraw');
Route::post('advisor/knowledge/{ref}/reindex', [AdvisorKnowledgeController::class, 'reindex'])->whereUuid('ref')->name('advisor.reindex');
Route::get('advisor/tools', [AdvisorPolicyController::class, 'read'])->name('advisor.tools');
Route::post('advisor/tools', [AdvisorPolicyController::class, 'save'])->name('advisor.tools.create');
Route::put('advisor/tools/{ref}', [AdvisorPolicyController::class, 'save'])->whereUuid('ref')->name('advisor.tools.update');
Route::get('orders', [RegionalOrderController::class, 'read'])->name('orders.index');
Route::get('orders/{ref}', [RegionalOrderController::class, 'read'])->whereUuid('ref')->name('orders.show');
Route::get('payment-accounts', [FinanceController::class, 'accounts'])->name('finance.accounts');
Route::post('payment-accounts', [FinanceController::class, 'enroll'])->name('finance.enroll');
Route::post('payment-accounts/{ref}/review', [FinanceController::class, 'confirm'])->whereUuid('ref')->name('finance.confirm');
Route::get('payments', [FinanceController::class, 'payments'])->name('finance.payments');
Route::post('payments/{ref}/record', [FinanceController::class, 'record'])->whereUuid('ref')->name('finance.record');
Route::post('payments/{ref}/review', [FinanceController::class, 'review'])->whereUuid('ref')->name('finance.review');
Route::get('reconciliation', [FinanceController::class, 'reconciliation'])->name('finance.cases');
Route::post('reconciliation/{ref}/resolve', [FinanceController::class, 'resolve'])->whereUuid('ref')->name('finance.resolve');
Route::get('order-claims', [InternationalClaimController::class, 'claims'])->name('refunds.claims');
Route::post('order-claims/{ref}/review', [InternationalClaimController::class, 'decision'])->whereUuid('ref')->name('refunds.decision');
Route::post('payments/{ref}/bank-return', [RefundController::class, 'bank'])->whereUuid('ref')->name('refunds.bank');
Route::post('orders/{ref}/refunds', [RefundController::class, 'store'])->whereUuid('ref')->name('refunds.store');
Route::get('fulfillments', [FulfillmentController::class, 'read'])->name('fulfillments.index');
Route::get('fulfillments/{ref}', [FulfillmentController::class, 'read'])->whereUuid('ref')->name('fulfillments.show');
Route::post('fulfillments/{ref}/assign', [FulfillmentController::class, 'doassign'])->whereUuid('ref')->name('fulfillments.assign');
Route::post('fulfillments/{ref}/ship', [FulfillmentController::class, 'doship'])->whereUuid('ref')->name('fulfillments.ship');
Route::post('fulfillments/{ref}/handover', [FulfillmentController::class, 'dohandover'])->whereUuid('ref')->name('fulfillments.handover');
Route::post('fulfillments/{ref}/return', [FulfillmentController::class, 'doreturn'])->whereUuid('ref')->name('fulfillments.return');
Route::post('fulfillments/{ref}/inspect', [FulfillmentController::class, 'doinspect'])->whereUuid('ref')->name('fulfillments.inspect');
Route::post('fulfillments/{ref}/complete', [FulfillmentController::class, 'docomplete'])->whereUuid('ref')->name('fulfillments.complete');
Route::get('audits', [ExchangeController::class, 'audits'])->name('audits');
if (app()->bound(\Webkul\Admin\Services\Regional\AdminHttp::class)) {
    Route::post('audits/exports', [ExportController::class, 'create'])->name('exports.create');
    Route::get('audits/exports/{ref}', [ExportController::class, 'status'])->whereUuid('ref')->name('exports.status');
    Route::get('audits/exports/{ref}/file', [ExportController::class, 'file'])->whereUuid('ref')->name('exports.file');
    // 仅预登录的受控回跳使用对端来源、单次 state 和内部核验，不能影响其他 web 写操作。
    Route::post('switch/accept', [ExchangeController::class, 'accept'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
        ->name('switch.accept');
}
