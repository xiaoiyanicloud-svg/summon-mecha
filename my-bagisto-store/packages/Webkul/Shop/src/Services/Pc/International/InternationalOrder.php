<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Core\Models\Channel;
use Webkul\Customer\Models\Customer;
use Webkul\Product\Models\Product;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\DomesticPricing;
use Webkul\Shop\Services\Pc\Orders\OrderLedger;
use Webkul\Shop\Services\Pc\Orders\RentalAllocations;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 外层事务已经锁住客户和提交键，原单、行、渠道预占、合同、档期及事件一起提交。 */
final class InternationalOrder
{
    public static function create(object $market, object $customer, array $input, array $preview,
        string $submission, string $previewKey): array
    {
        foreach (array_keys(DomesticPricing::selection($market, $preview['input'])) as $productId) {
            DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            foreach (['product_inventories', 'product_ordered_inventories'] as $table) {
                DB::table($table)->where('product_id', $productId)->orderBy('id')->lockForUpdate()->get();
            }
        }
        $result = InternationalPricing::calculate($market, $customer, $preview['input'], true);
        $public = $result['public'];
        Guard::check($public['can_submit'] && hash_equals($preview['digest'], $result['digest'])
            && strtotime($preview['deadline']) > time(), 409, 'RECONFIRM_REQUIRED');
        $address = $result['address'];
        $location = ['first_name' => trim($input['contact']['name']), 'last_name' => '', 'email' => $customer->email,
            'address' => $address->address, 'phone' => $input['contact']['phone'], 'country' => $address->country,
            'state' => $address->state, 'city' => $address->city, 'postcode' => $address->postcode];
        $lines = [];
        foreach ($result['states'] as $i => $state) {
            $product = $state['product']['product'];
            $item = $public['items'][$i];
            $unit = LocalMoney::decimal($market, (int) $item['unit_minor'] * ($state['plan']['duration_days'] ?? 1));
            $line = LocalMoney::decimal($market, (int) $item['line_minor']);
            $tax = LocalMoney::decimal($market, (int) $state['totals']['tax_extra_minor']);
            $lines[] = ['product_id' => $product->id, 'product_type' => Product::class, 'type' => $product->type,
                'sku' => $product->sku, 'name' => $state['product']['titles']['en'] ?? $product->sku,
                'qty_ordered' => $item['quantity'], 'price' => $unit, 'base_price' => $unit, 'total' => $line,
                'base_total' => $line, 'tax_amount' => $tax, 'base_tax_amount' => $tax,
                'additional' => ['pc_source' => 'pc.intl', 'line' => $item['offer_ref']]
                    + (isset($state['skill']) ? ['skill' => ['device_id' => $state['skill']['device_id'],
                        'version_id' => $state['skill']['version_id']]] : [])];
        }
        $order = self::write($market, $customer, $public['flow'], $public['totals'], $location, $lines, $preview['input']['mode']);
        $context = OrderLedger::context($market, $order, $result['area'], $public['flow'], 'pc.intl', $submission,
            $previewKey, $input['terms_hash'], $public['totals'], null, $input['invoice_preference'] ?? false);
        $saved = DB::table('order_items')->where('order_id', $order->id)->whereNull('parent_id')->orderBy('id')->get();
        Guard::check(count($saved) === count($lines), 409, 'STATE_CONFLICT');
        foreach ($saved as $i => $line) {
            $state = $result['states'][$i];
            $item = $public['items'][$i];
            if ($public['flow'] === 'skills') {
                \Webkul\Shop\Services\Pc\Skills\SkillPurchase::attach($market, $context, $line, $state['skill']);
            } else {
                $held = DB::table('product_ordered_inventories')->where(['product_id' => $line->product_id,
                    'channel_id' => $market->channel_id])->lockForUpdate()->sole();
                Guard::check($line->product_id === $lines[$i]['product_id'] && $item['quantity'] === (int) $line->qty_ordered
                    && $held->qty === $state['stock']['reserved'] + $item['quantity'], 409, 'STOCK_CONFLICT');
                DB::table('pc_market_holds')->insert(['context_id' => $context->id, 'order_item_id' => $line->id,
                    'product_id' => $line->product_id, 'inventory_source_id' => (int) $state['offer']->source_key,
                    'partner_id' => $state['facts']['partner']->id, 'capability_id' => $state['facts']['cap']->id,
                    'quantity' => $item['quantity'], 'status' => 'held', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            }
            if ($public['flow'] === 'rent') {
                RentalAllocations::reserve($market, $context, $line, $state, null);
            }
            OrderLedger::line($context, $line, $state['offer']->id, $item['offer_ref'], $item, $item['unit'],
                (string) $public['price_versions'][$i], $state['totals'], $state['calendar']['schedule'] ?? null,
                ['mode' => $state['plan']['mode'], 'evidence_rev' => $state['decision']['evidence_rev'],
                    'source_ref' => $state['facts']['source']->ref, 'seller_key' => $state['offer']->seller_key,
                    'price' => $state['price'], 'revision' => $state['policy']['revision']]);
        }
        MarketContract::freeze($context, $result);
        $receipt = ['local_id' => $order->id, 'submission_hash' => $submission];
        Guard::check(DB::table('order_submissions')->where('submission', $submission)->whereNull('receipt')
            ->update(['receipt' => Shape::encode($receipt)]) === 1, 409, 'STATE_CONFLICT');

        return $receipt;
    }

    public static function write(object $market, object $customer, string $flow, array $totals,
        array $location, array $lines, string $mode): object
    {
        Guard::check(DB::transactionLevel() > 0 && $market->runtime_region === 'INTL'
            && ! core()->getConfigData('emails.general.notifications.emails.general.notifications.new_order'),
            409, 'CHANNEL_UNAVAILABLE');
        $channel = DB::table('channels as c')->join('currencies as u', 'c.base_currency_id', '=', 'u.id')
            ->where(['c.id' => $market->channel_id, 'u.code' => $market->currency])->sharedLock()->first(['c.code']);
        Guard::check($channel !== null, 409, 'CHANNEL_UNAVAILABLE');
        $qty = array_sum(array_column($lines, 'qty_ordered'));
        $amounts = [];
        foreach (['grand_total' => 'order_due_minor', 'sub_total' => 'goods_minor', 'tax_amount' => 'tax_extra_minor',
            'shipping_amount' => 'delivery_minor', 'discount_amount' => 'discount_minor'] as $column => $key) {
            $value = LocalMoney::value($market, $totals[$key]);
            if ($key === 'goods_minor') {
                // 旧单没有服务费列，计入不含运费及税款的小计，在行和合同中另列。
                $value += LocalMoney::value($market, $totals['service_minor']);
            }
            $amounts[$column] = $amounts['base_'.$column] = LocalMoney::decimal($market, $value);
        }
        $order = app(OrderRepository::class)->create($amounts + [
            'order_type' => ['parts' => 'accessory', 'skills' => 'skill'][$flow] ?? $flow, 'customer_type' => Customer::class,
            'customer_id' => $customer->id, 'customer_email' => $customer->email, 'is_guest' => false,
            'customer_first_name' => $location['first_name'], 'customer_last_name' => $location['last_name'],
            'channel_id' => $market->channel_id, 'channel_name' => $channel->code, 'channel_type' => Channel::class,
            'base_currency_code' => $market->currency, 'channel_currency_code' => $market->currency,
            'order_currency_code' => $market->currency, 'total_item_count' => count($lines), 'total_qty_ordered' => $qty,
            'shipping_method' => $mode, 'shipping_title' => $mode, 'items' => $lines,
            'billing_address' => ['address_type' => 'order_billing'] + $location,
            'shipping_address' => ['address_type' => 'order_shipping'] + $location,
            'payment' => ['method' => 'regional_contract', 'method_title' => 'Contract']]);
        $row = DB::table('orders')->where('id', $order->id)->lockForUpdate()->sole();
        Guard::check($row->status === 'pending' && $row->customer_id === $customer->id
            && LocalMoney::fromDecimal($market, $row->grand_total) === (int) $totals['order_due_minor'], 409, 'STATE_CONFLICT');

        return $row;
    }

    public static function cancel(Request $request, object $market, object $customer, string $ref, array $input): array
    {
        $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
        $context = OrderLedger::find($market, $order, true);
        Guard::check($context?->source === 'pc.intl', 404, 'NOT_FOUND');

        return PcIdentity::once($request, $customer, 'orders.cancel', [$ref, $input],
            static function () use ($market, $order, $context, $ref, $input) {
                Guard::check(in_array($market->code, explode(',', (string) getenv('PC_CANCEL_MARKETS', true)), true)
                    && CustomerRecords::version($order) === $input['version'] && $order->status === 'pending'
                    && ! DB::table('pc_order_cancellations')->where('context_id', $context->id)->lockForUpdate()->first(),
                    409, 'STATE_CONFLICT');
                $review = DB::table('payment_attempts')->where('order_id', $order->id)
                    ->whereNotIn('status', ['rejected', 'failed', 'expired'])->lockForUpdate()->first() !== null
                    || DB::table('reconciliation_cases')->where('order_id', $order->id)->where('status', '<>', 'closed')
                        ->lockForUpdate()->first() !== null;
                $reference = (string) Str::uuid();
                DB::table('pc_order_cancellations')->insert(['ref' => $reference, 'context_id' => $context->id,
                    'status' => $review ? 'pending_review' : 'canceled', 'reason' => Crypt::encryptString($input['reason']),
                    'created_at' => now('UTC'), 'released_at' => $review ? null : now('UTC')]);
                if (! $review) {
                    self::release($context);
                }

                return ['ref' => $ref, 'request_ref' => $reference, 'status' => $review ? 'pending_review' : 'canceled',
                    'inventory_released' => ! $review];
            });
    }

    public static function release(object $context): void
    {
        $rows = DB::table('pc_market_holds')->where('context_id', $context->id)->orderBy('product_id')->lockForUpdate()->get();
        if ($context->flow === 'skills') {
            $id = DB::table('order_items')->where('order_id', $context->order_id)->lockForUpdate()->sole()->id;
            \Webkul\Shop\Services\Pc\Skills\SkillRecovery::stop($context, $id, 'cancelled');
            Guard::check($rows->isEmpty() && DB::table('order_items')->where('order_id', $context->order_id)
                ->whereRaw('COALESCE(qty_canceled, 0) = 0 AND COALESCE(qty_shipped, 0) = 0')->update(['qty_canceled' => 1]) === 1,
                409, 'STATE_CONFLICT');
        }
        Guard::check(($rows->isNotEmpty() || $context->flow === 'skills') && $rows->every(fn ($h) => $h->status === 'held'), 409, 'STOCK_CONFLICT');
        foreach ($rows as $hold) {
            Guard::check(DB::table('product_ordered_inventories')->where(['product_id' => $hold->product_id,
                'channel_id' => $context->channel_id])->where('qty', '>=', $hold->quantity)->decrement('qty', $hold->quantity) === 1,
                409, 'STOCK_CONFLICT');
            Guard::check(DB::table('order_items')->where(['id' => $hold->order_item_id, 'order_id' => $context->order_id])
                ->whereRaw('COALESCE(qty_shipped, 0) = 0 AND COALESCE(qty_canceled, 0) = 0')->update(['qty_canceled' => $hold->quantity]) === 1, 409, 'STOCK_CONFLICT');
        }
        DB::table('pc_market_holds')->where('context_id', $context->id)->update(['status' => 'released', 'updated_at' => now('UTC')]);
        if ($context->flow === 'rent') {
            RentalAllocations::cancel($context);
        }
        Guard::check(DB::table('orders')->where(['id' => $context->order_id, 'status' => 'pending'])
            ->update(['status' => 'canceled', 'updated_at' => now('UTC')]) === 1, 409, 'STATE_CONFLICT');
    }
}
