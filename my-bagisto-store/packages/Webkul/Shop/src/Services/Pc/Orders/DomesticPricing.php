<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Market\PriceBook;
use Webkul\Shop\Services\Market\PricingTerms;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class DomesticPricing
{
    public static function address(object $market, object $area, ?object $customer, mixed $ref, bool $lock): ?object
    {
        if ($ref === null) {
            return null;
        }
        Shape::valid(Shape::uuid($ref));
        Guard::check($customer !== null, 401, 'AUTH_REQUIRED');
        $row = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'addresses'),
            $market, 'addresses', $ref, $lock);
        Guard::check($row->country === $market->country && $row->state === (string) $area->subdivision
            && $row->city === $area->city_code && trim((string) $row->address) !== '', 422, 'AREA_MISMATCH');

        return $row;
    }

    /** 仅还原服务端目录关联，不信任浏览器传来的本地商品、卖家、价格或仓位。 */
    public static function selection(object $market, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['flow', 'area_ref', 'mode', 'items', 'start_on',
            'duration_days', 'address_ref', 'coupon_code', 'approval_ref', 'device_ref']) && Shape::uuid($input['area_ref'] ?? null)
            && in_array($input['flow'] ?? null, ['buy', 'rent', 'parts', 'skills'], true)
            && in_array($input['mode'] ?? null, $input['flow'] === 'skills' ? ['onsite', 'remote'] : ['shipping', 'onsite'], true)
            && is_array($input['items'] ?? null) && array_is_list($input['items']) && count($input['items']) >= 1
            && count($input['items']) <= 20);
        Shape::valid($input['flow'] === 'skills'
            ? Shape::uuid($input['device_ref'] ?? null) && count($input['items']) === 1
                && ($input['items'][0]['quantity'] ?? 0) === 1 && ! isset($input['approval_ref'])
            : ! isset($input['device_ref']));
        $rent = $input['flow'] === 'rent';
        Shape::valid($rent ? isset($input['start_on'], $input['duration_days']) :
            ! array_intersect(array_keys($input), ['start_on', 'duration_days']));
        if (isset($input['approval_ref'])) {
            Shape::valid(is_string($input['approval_ref']) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $input['approval_ref'])
                && $input['flow'] !== 'parts' && count($input['items']) === 1 && ! isset($input['items'][0]['rental_plan_ref']));
        }
        Guard::check(! isset($input['coupon_code']), 422, 'COUPON_NOT_APPLICABLE');
        $selection = [];
        foreach ($input['items'] as $item) {
            Shape::valid(is_array($item) && ! array_diff(array_keys($item), ['offer_ref', 'variant_ref', 'quantity',
                'rental_plan_ref', 'compatibility']) && Shape::uuid($item['offer_ref'] ?? null)
                && Shape::uuid($item['variant_ref'] ?? null) && is_int($item['quantity'] ?? null)
                && $item['quantity'] >= 1 && $item['quantity'] <= 999
                && (! isset($item['rental_plan_ref']) || ($rent && Shape::uuid($item['rental_plan_ref']))));
            $row = DB::table('market_offers as o')->join('site_listings as l', 'o.listing_id', '=', 'l.id')
                ->join('local_catalog_links as c', 'l.link_id', '=', 'c.id')
                ->where(['o.market_id' => $market->id, 'l.market_id' => $market->id, 'o.ref' => $item['offer_ref'],
                    'l.flow' => $input['flow'], 'o.state' => 'active'])
                ->first(['l.product_id', 'c.public_ref', 'o.id as offer_id']);
            Guard::check($row !== null, 404, 'NOT_FOUND');
            Guard::check(! isset($selection[$row->product_id]), 422, 'SPLIT_REQUIRED');
            $selection[$row->product_id] = ['item' => $item, 'id' => $row->public_ref, 'offer_id' => $row->offer_id];
        }
        ksort($selection, SORT_NUMERIC);

        return $selection;
    }

    public static function calculate(object $market, ?object $customer, array $input, bool $create = false): array
    {
        $selection = self::selection($market, $input);
        $flow = $input['flow'];
        $settings = CheckoutPolicy::read($market, $flow, $create);
        Guard::check($settings !== null, 403, 'FEATURE_DISABLED');
        Guard::check(! isset($input['approval_ref']) || $customer !== null, 401, 'AUTH_REQUIRED');
        $states = $lines = $versions = $revisions = $items = [];
        $days = $input['duration_days'] ?? 1;
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
        $type = ['parts' => 'accessory', 'skills' => 'skill'][$flow] ?? $flow;
        $methods = $seller = $area = null;
        foreach ($selection as $productId => $entry) {
            $item = $entry['item'];
            $variant = $item['variant_ref'];
            $plan = array_intersect_key($input, array_flip(['area_ref', 'flow', 'mode', 'duration_days', 'start_on', 'device_ref']));
            $plan['quantity'] = $item['quantity'];
            $options = CheckoutPolicy::options($market, $flow, $variant);
            if ($flow === 'parts') {
                Guard::check($options['fit'] !== null && is_array($item['compatibility'] ?? null)
                    && Shape::digest($options['fit']) === Shape::digest($item['compatibility']), 422, 'COMPATIBILITY_REQUIRED');
                $plan['model_ref'] = $options['fit']['model_ref'];
            } else {
                Shape::valid(! isset($item['compatibility']));
            }
            $state = app(Availability::class)->assess($market->code, ['public_id' => $entry['id'], 'plan' => $plan,
                'variant_ref' => $variant, 'offer_ref' => $item['offer_ref']], '', $customer?->id);
            Guard::check($state['decision']['decision'] === 'CHECKOUT' && $state['listing']->product_id === $productId
                && $entry['offer_id'] === $state['offer']->id, 409, 'RECONFIRM_REQUIRED');
            $offer = $state['offer'];
            $area ??= $state['area'];
            $seller ??= [$offer->seller_key, $offer->source_kind];
            Guard::check($seller === [$offer->seller_key, $offer->source_kind] && $area->id === $state['area']->id,
                422, 'SPLIT_REQUIRED');
            $planId = null;
            if (isset($item['rental_plan_ref'])) {
                Guard::check(in_array($item['rental_plan_ref'], array_column($options['plans'], 'ref'), true), 422, 'INVALID_PLAN');
                $planId = $settings['plans'][$variant][$item['rental_plan_ref']]['id'];
                $state['price'] = PriceBook::current($state['market'], $state['listing'], $offer,
                    'standard', null, $item['quantity'], $days, $planId);
                $state['totals'] = PricingTerms::totals($state['price'], $item['quantity'], $days);
            }
            $lines[] = ['product_id' => $productId, 'sku_id' => $offer->sku_kind === 'merchant_sku' ? $offer->sku_id : null,
                'rental_plan_id' => $planId, 'qty' => $item['quantity'], 'rent_days' => $days];
            $states[] = $state;
            $versions[] = $state['price']['price_version'];
            $revisions[] = $state['decision']['evidence_rev'];
            $expires = min($expires, $state['decision']['expires_at']);
            $methods = $methods === null ? $state['policy']['methods'] : array_intersect_key($methods, $state['policy']['methods']);
        }
        $address = self::address($market, $area, $customer, $input['address_ref'] ?? null, $create);
        $raw = ['type' => $type, 'rent_days' => $days] + (count($lines) === 1 ? $lines[0] : ['items' => $lines]);
        if (isset($input['approval_ref'])) {
            $raw['approval_ref'] = $input['approval_ref'];
        }
        if ($flow === 'rent') {
            $raw['startDate'] = $input['start_on'];
            $raw['endDate'] = $states[0]['calendar']['schedule']['end_exclusive'];
        }
        if ($flow === 'skills') {
            $raw['device_id'] = $states[0]['skill']['device_id'];
        }
        $calc = app(DomesticEngine::class)->calculate($customer, $market, $raw);
        Guard::check(count($calc['preview_lines']) === count($states), 409, 'RECONFIRM_REQUIRED');
        $goods = $deposit = 0;
        foreach (array_values($selection) as $i => $entry) {
            $line = $calc['preview_lines'][$i];
            $state = $states[$i];
            $rate = $state['price'];
            $terms = $lines[$i];
            $unit = (int) round($line['unit_price'] * 100);
            if ($line['approval_applied']) {
                Guard::check($calc['approval'] && $calc['approval']->unit_cents === $unit && $unit > 0, 409, 'RECONFIRM_REQUIRED');
                $rate['money']['amount_minor'] = (string) $unit;
                $versions[$i] = Shape::digest([$versions[$i], $calc['approval']->id, $unit, $calc['approval']->expires_at]);
            }
            $amounts = PricingTerms::totals($rate, $terms['qty'], $days);
            Guard::check($line['product_id'] === $terms['product_id'] && $line['sku_id'] === $terms['sku_id']
                && $line['plan_id'] === $terms['rental_plan_id'] && $line['qty'] === $terms['qty'] && $line['rent_days'] === $days
                && (string) $unit === $rate['money']['amount_minor'] && $unit > 0 && $unit <= 1000000000
                && (int) round($line['line_total'] * 100) === (int) $amounts['goods_minor']
                && (int) round((float) $line['deposit_yuan'] * 100) === (int) $amounts['deposit_separate_minor'],
                409, 'RECONFIRM_REQUIRED');
            $goods += (int) $amounts['goods_minor'];
            $deposit += (int) $amounts['deposit_separate_minor'];
            Guard::check($goods + $deposit <= 9999999999, 422, 'AMOUNT_OUT_OF_RANGE');
            $states[$i]['totals'] = $amounts;
            $items[] = $entry['item'] + ['unit_minor' => (string) $unit, 'unit' => $rate['unit'],
                'line_minor' => $amounts['goods_minor'], 'deposit_minor' => $amounts['deposit_separate_minor'],
                'approval_applied' => $line['approval_applied'], 'public_id' => $entry['id']];
        }
        Guard::check($goods === (int) round($calc['total'] * 100) && $deposit === $calc['total_deposit_cents']
            && (float) $calc['discount'] === 0.0, 409, 'RECONFIRM_REQUIRED');
        $totals = ['currency' => 'CNY', 'exponent' => 2, 'goods_minor' => (string) $goods, 'discount_minor' => '0',
            'tax_extra_minor' => '0', 'delivery_minor' => '0', 'service_minor' => '0', 'order_due_minor' => (string) $goods,
            'deposit_separate_minor' => (string) $deposit, 'funds_required_minor' => (string) ($goods + $deposit)];
        $methods = DomesticMethods::active($market, $methods);
        $warnings = $address ? [] : ['ADDRESS_REQUIRED'];
        if (! $methods) {
            $warnings[] = 'PAYMENT_UNAVAILABLE';
        }
        $public = compact('items', 'totals', 'warnings', 'flow') + [
            'can_submit' => (bool) ($settings['create'] ?? false) && $methods && $address
                && \Webkul\Shop\Services\Region\RegionalModules::installed('pc.transfers')
                && ($flow !== 'rent' || RentalAllocations::enabled($market))
                && ($flow === 'skills' || SharedInventory::admitted($market->channel_id, array_keys($selection))), 'price_versions' => $versions,
            'allowed_methods' => array_keys($methods), 'timezone' => $area->timezone, 'area_ref' => $area->ref,
            'start_on' => $raw['startDate'] ?? null, 'last_on' => $states[0]['calendar']['schedule']['last_on'] ?? null,
            'end_exclusive' => $raw['endDate'] ?? null, 'address_ref' => $input['address_ref'] ?? null];
        $digest = Shape::digest([$public, $input, $settings, $revisions, $methods, $address ? CustomerRecords::version($address) : null]);

        return compact('public', 'raw', 'expires', 'digest', 'states', 'address', 'area', 'methods');
    }
}
