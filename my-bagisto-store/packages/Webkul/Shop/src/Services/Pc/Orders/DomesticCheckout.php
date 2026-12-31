<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class DomesticCheckout
{
    public static function submit(Request $request, array $input): array
    {
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request, true, true);
        Guard::check(($market->runtime_region === 'CN'
            || ($market->runtime_region === 'INTL' && RegionalModules::installed('intl.orders')))
            && RegionalModules::installed('pc.orders'), 403, 'FEATURE_DISABLED');
        Shape::valid(! array_diff(array_keys($input), ['preview_ref', 'terms_hash', 'confirmation', 'contact',
            'address_ref', 'invoice_preference']) && Shape::uuid($input['preview_ref'] ?? null)
            && is_string($input['terms_hash'] ?? null) && ($input['confirmation'] ?? null) === true
            && is_array($input['contact'] ?? null) && Shape::uuid($input['address_ref'] ?? null)
            && (! isset($input['invoice_preference']) || is_bool($input['invoice_preference'])));
        $contact = $input['contact'];
        Shape::valid(! array_diff(array_keys($contact), ['name', 'phone', 'email']) && is_string($contact['name'] ?? null)
            && trim($contact['name']) !== '' && mb_strlen($contact['name']) <= 64 && ! preg_match('/[\x00-\x1F]/', $contact['name'])
            && is_string($contact['phone'] ?? null) && preg_match('/^[+0-9() -]{6,32}$/D', $contact['phone'])
            && strlen(preg_replace('/\D/', '', $contact['phone'])) >= 6
            && (! isset($contact['email']) || $contact['email'] === $customer->email));

        $receipt = PcIdentity::once($request, $customer, 'orders.store', $input,
            static fn () => self::create($request, $market, $customer, $input));
        $owned = CustomerRecords::owned($market, $customer->id, 'orders');
        $row = $owned->where('id', $receipt['local_id'])->lockForUpdate()->first();
        Guard::check($row && $row->channel_id === $market->channel_id, 404, 'NOT_FOUND');
        $context = OrderLedger::find($market, $row);
        Guard::check($context && $context->submission_hash === $receipt['submission_hash'], 409, 'STATE_CONFLICT');

        return CustomerOrders::project($market, $row, true) + ['replayed' => $receipt['replayed']];
    }

    private static function create(Request $request, object $market, object $customer, array $input): array
    {
        $preview = PreviewBook::read($request, $customer, $input['preview_ref'], $input['terms_hash']);
        $choice = $preview['input'];
        Guard::check(($choice['address_ref'] ?? null) === $input['address_ref'], 409, 'RECONFIRM_REQUIRED');
        Guard::check($choice['flow'] !== 'rent' || RentalAllocations::enabled($market), 403, 'SCHEDULE_DISABLED');
        if ($market->runtime_region === 'CN') {
            Guard::check(CheckoutPolicy::read($market, $choice['flow'], true) !== null
                && RegionalModules::installed('pc.transfers'), 403, 'FEATURE_DISABLED');
            $policy = \Webkul\Shop\Services\Market\PublicSupply::policy($market, $choice['flow']);
            Guard::check($policy !== null, 409, 'RECONFIRM_REQUIRED');
            Guard::check((bool) DomesticMethods::active($market, $policy['methods'] ?? []), 409, 'PAYMENT_UNAVAILABLE');
        }
        $key = 'pc.'.PcIdentity::fingerprint(Shape::encode([$market->code, $customer->id, $request->header('Idempotency-Key')]));
        $submission = hash('sha256', 'customer:'.$customer->id.'|'.$key);
        $digest = PcIdentity::fingerprint(Shape::encode([$market->code, $customer->id, $input]));
        $fresh = DB::table('order_submissions')->insertOrIgnore(['submission' => $submission, 'payload_hash' => $digest,
            'created_at' => now()]);
        $saved = DB::table('order_submissions')->where('submission', $submission)->lockForUpdate()->first();
        Guard::check($fresh && $saved && $saved->payload_hash === $digest, 409, 'IDEMPOTENCY_CONFLICT');
        $previewKey = Shape::digest([$customer->id, $input['preview_ref']]);
        Guard::check(! DB::table('pc_order_contexts')->where(['market_id' => $market->id, 'customer_id' => $customer->id,
            'preview_digest' => $previewKey])->lockForUpdate()->first(), 409, 'PREVIEW_CONSUMED');
        Guard::check($choice['flow'] !== 'rent' || RentalAllocations::enabled($market), 403, 'SCHEDULE_DISABLED');
        if ($market->runtime_region === 'INTL') {
            return \Webkul\Shop\Services\Pc\International\InternationalOrder::create(
                $market, $customer, $input, $preview, $submission, $previewKey);
        }
        $selection = DomesticPricing::selection($market, $choice);
        Guard::check(RegionalModules::installed('pc.transfers') && ($choice['flow'] === 'skills'
            || SharedInventory::admitted($market->channel_id, array_keys($selection))),
            403, 'FEATURE_DISABLED');
        foreach (array_keys($selection) as $id) {
            DB::table('products')->where('id', $id)->lockForUpdate()->first();
            foreach (['product_inventories', 'product_ordered_inventories', 'merchant_product_exts', 'merchant_product_skus',
                'merchant_rental_plans'] as $table) {
                DB::table($table)->where('product_id', $id)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            if (isset($choice['approval_ref'])) {
                DB::table('merchant_price_approvals')->where(['product_id' => $id, 'customer_id' => $customer->id])
                    ->orderBy('id')->lockForUpdate()->get(['id']);
            }
        }
        $result = DomesticPricing::calculate($market, $customer, $choice, true);
        Guard::check(hash_equals($preview['digest'], $result['digest']) && strtotime($preview['deadline']) > time()
            && strtotime($result['expires']) > time(), 409, 'RECONFIRM_REQUIRED');
        Guard::check((bool) $result['methods'], 409, 'PAYMENT_UNAVAILABLE');
        $address = $result['address'];
        $data = $result['raw'] + ['name' => trim($input['contact']['name']), 'phone' => $input['contact']['phone'],
            'country' => $address->country, 'city' => $address->city, 'state' => $address->state, 'address' => $address->address,
            'postcode' => $address->postcode ?? '', 'submission_key' => $key, 'confirm_price' => true];
        foreach ($result['public']['items'] as $i => $approved) {
            $price = $approved['unit_minor'] / 100;
            if (isset($data['items'])) {
                $data['items'][$i]['price'] = $price;
            } else {
                $data['price'] = $price;
            }
        }
        $id = app(DomesticEngine::class)->place($customer, $data);
        $order = DB::table('orders')->where(['id' => $id, 'customer_id' => $customer->id])->lockForUpdate()->first();
        $public = $result['public'];
        Guard::check($order && CustomerOrders::amount($order->grand_total, 'CNY', 2)['amount_minor'] === $public['totals']['order_due_minor'],
            409, 'RECONFIRM_REQUIRED');
        $context = OrderLedger::context($market, $order, $result['area'], $choice['flow'], 'pc.cn', $submission,
            $previewKey, $input['terms_hash'], $public['totals'], null, $input['invoice_preference'] ?? false);
        $lines = DB::table('order_items')->where('order_id', $id)->whereNull('parent_id')->orderBy('id')->get();
        Guard::check($lines->count() === count($result['states']), 409, 'STATE_CONFLICT');
        foreach ($result['states'] as $i => $state) {
            $line = $lines[$i];
            $item = $public['items'][$i];
            Guard::check($line->product_id === $state['listing']->product_id && (int) $line->qty_ordered === $item['quantity']
                && CustomerOrders::amount($line->total, 'CNY', 2)['amount_minor'] === $item['line_minor'], 409, 'RECONFIRM_REQUIRED');
            if ($choice['flow'] === 'skills') {
                \Webkul\Shop\Services\Pc\Skills\SkillPurchase::attach($market, $context, $line, $state['skill']);
            }
            if ($choice['flow'] === 'rent') {
                $merchant = DB::table('merchant_orders')->where(['bagisto_order_id' => $id,
                    'product_id' => $line->product_id, 'sku_id' => $state['offer']->sku_id, 'fulfillment_type' => 'rental'])
                    ->lockForUpdate()->sole();
                Guard::check($merchant->qty === $item['quantity']
                    && (string) $merchant->deposit_cents === $item['deposit_minor'], 409, 'STATE_CONFLICT');
                RentalAllocations::reserve($market, $context, $line, $state, $merchant->id);
            }
            OrderLedger::line($context, $line, $state['offer']->id, $item['offer_ref'], $item, $item['unit'],
                $public['price_versions'][$i], $state['totals'], $state['calendar']['schedule'] ?? null,
                ['evidence_rev' => $state['decision']['evidence_rev'], 'mode' => $state['plan']['mode'],
                    'source_ref' => $state['facts']['source']->ref, 'seller_key' => $state['offer']->seller_key,
                    'methods' => $result['methods'], 'revision' => $state['policy']['revision']]);
        }
        $receipt = ['local_id' => $id, 'submission_hash' => $submission];
        Guard::check(DB::table('order_submissions')->where('submission', $submission)->whereNull('receipt')
            ->update(['receipt' => Shape::encode($receipt)]) === 1, 409, 'STATE_CONFLICT');

        return $receipt;
    }
}
