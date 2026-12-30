<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\DomesticEngine;
use Webkul\Shop\Services\Pc\Orders\OrderLedger;
use Webkul\Shop\Services\Pc\Orders\SharedInventory;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class CancelOrderController
{
    use PcAction;

    public function handle(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static function ($code, $input) use ($request, $ref) {
            $market = CustomerRecords::market($request);
            $customer = PcIdentity::current($request, true, true);
            Shape::fields($input, ['version', 'reason']);
            Shape::valid(is_string($input['version']) && is_string($input['reason']) && trim($input['reason']) !== ''
                && mb_strlen($input['reason']) <= 500);
            if ($market->runtime_region === 'INTL' && RegionalModules::installed('intl.funds')) {
                return \Webkul\Shop\Services\Pc\International\InternationalOrder::cancel($request, $market, $customer, $ref, $input);
            }
            Guard::check($market->runtime_region === 'CN' && RegionalModules::installed('pc.cancellations'), 403, 'FEATURE_DISABLED');
            $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
            $context = OrderLedger::find($market, $order, true);
            Guard::check($context?->source === 'pc.cn', 409, 'STATE_CONFLICT');

            return PcIdentity::once($request, $customer, 'orders.cancel', [$ref, $input],
                static function () use ($market, $order, $context, $ref, $input, $customer) {
                    Guard::check(in_array($market->code, explode(',', (string) getenv('PC_CANCEL_MARKETS', true)), true),
                        403, 'FEATURE_DISABLED');
                    Guard::check(CustomerRecords::version($order) === $input['version']
                        && in_array($order->status, ['pending', 'pending_payment'], true)
                        && ! DB::table('pc_order_cancellations')->where('context_id', $context->id)->lockForUpdate()->first(),
                        409, 'STATE_CONFLICT');
                    $review = SharedInventory::unsettled($order->id);
                    $reference = (string) Str::uuid();
                    DB::table('pc_order_cancellations')->insert(['ref' => $reference, 'context_id' => $context->id,
                        'status' => 'pending_review', 'reason' => Crypt::encryptString($input['reason']), 'created_at' => now('UTC')]);
                    if (! $review) {
                        Guard::check(! core()->getConfigData('emails.general.notifications.emails.general.notifications.cancel_order'),
                            409, 'NOTIFICATION_REVIEW_REQUIRED');
                        app(DomesticEngine::class)->cancelOwned($customer, $order->id);
                        Guard::check(DB::table('pc_order_cancellations')->where(['ref' => $reference, 'status' => 'canceled'])
                            ->lockForUpdate()->first() !== null, 409, 'STATE_CONFLICT');
                    }

                    return ['ref' => $ref, 'request_ref' => $reference, 'status' => $review ? 'pending_review' : 'canceled',
                        'inventory_released' => ! $review];
                });
        });
    }
}
