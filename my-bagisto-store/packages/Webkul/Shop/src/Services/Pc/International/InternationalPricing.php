<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\CheckoutPolicy;
use Webkul\Shop\Services\Pc\Orders\DomesticPricing;
use Webkul\Shop\Services\Pc\Orders\RentalAllocations;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class InternationalPricing
{
    public static function calculate(object $market, ?object $customer, array $input, bool $create = false): array
    {
        $selection = DomesticPricing::selection($market, $input);
        $flow = $input['flow'];
        $settings = MarketContract::policy($market, $flow, $create);
        Guard::check($settings && ! isset($input['approval_ref']) && ! isset($input['coupon_code']), 403, 'FEATURE_DISABLED');
        $expires = min($settings['valid_until'], gmdate('Y-m-d\TH:i:s\Z', time() + 60));
        $states = $versions = $revisions = $items = [];
        $methods = $area = $provider = null;
        foreach ($selection as $productId => $entry) {
            $item = $entry['item'];
            Shape::valid(! isset($item['rental_plan_ref']));
            $plan = array_intersect_key($input, array_flip(['area_ref', 'flow', 'mode', 'duration_days', 'start_on', 'device_ref']));
            $plan['quantity'] = $item['quantity'];
            if ($flow === 'parts') {
                $fit = CheckoutPolicy::options($market, $flow, $item['variant_ref'])['fit'];
                Guard::check($fit && is_array($item['compatibility'] ?? null)
                    && Shape::digest($fit) === Shape::digest($item['compatibility']), 422, 'COMPATIBILITY_REQUIRED');
                $plan['model_ref'] = $fit['model_ref'];
            } else {
                Shape::valid(! isset($item['compatibility']));
            }
            $state = app(Availability::class)->assess($market->code, ['public_id' => $entry['id'], 'plan' => $plan,
                'variant_ref' => $item['variant_ref'], 'offer_ref' => $item['offer_ref']], '', $customer?->id);
            Guard::check($state['decision']['decision'] === 'CHECKOUT' && $state['market']->id === $market->id
                && $state['listing']->product_id === $productId && $state['offer']->id === $entry['offer_id']
                && $state['offer']->source_kind === ($flow === 'skills' ? 'service' : 'warehouse'), 409, 'RECONFIRM_REQUIRED');
            $area ??= $state['area'];
            $provider ??= [$state['facts']['partner']->id, $state['facts']['cap']->id, $state['offer']->source_key];
            Guard::check($provider === [$state['facts']['partner']->id, $state['facts']['cap']->id, $state['offer']->source_key]
                && $area->id === $state['area']->id && $settings['seller_ref'] === $state['offer']->seller_key, 422, 'SPLIT_REQUIRED');
            $approved = MarketContract::methods($market, $settings, $state['policy']['methods']);
            if ($methods === null) {
                $methods = $approved;
            } else {
                foreach ($methods as $name => $info) {
                    if (($approved[$name] ?? null) !== $info) {
                        unset($methods[$name]);
                    }
                }
            }
            $price = $state['price'];
            $totals = $state['totals'];
            $items[] = $item + ['unit_minor' => $price['money']['amount_minor'], 'unit' => $price['unit'],
                'line_minor' => $totals['goods_minor'], 'deposit_minor' => $totals['deposit_separate_minor'],
                'public_id' => $entry['id'], 'approval_applied' => false, 'scope' => $price['scope']];
            $versions[] = $price['price_version'];
            $revisions[] = $state['decision']['evidence_rev'];
            $states[] = $state;
            $expires = min($expires, $state['decision']['expires_at']);
        }
        $address = DomesticPricing::address($market, $area, $customer, $input['address_ref'] ?? null, $create);
        $totals = LocalMoney::total($market, array_column($states, 'totals'));
        $warnings = $address ? [] : ['ADDRESS_REQUIRED'];
        if (! $methods) {
            $warnings[] = 'PAYMENT_UNAVAILABLE';
        }
        $public = compact('items', 'totals', 'warnings', 'flow') + [
            'contract' => $methods ? MarketContract::terms($settings, $methods) : null,
            'can_submit' => ($settings['create'] ?? false) === true && $address && $methods
                && ($flow !== 'rent' || RentalAllocations::enabled($market)),
            'price_versions' => $versions, 'allowed_methods' => array_keys($methods), 'timezone' => $area->timezone,
            'area_ref' => $area->ref, 'address_ref' => $input['address_ref'] ?? null, 'start_on' => $input['start_on'] ?? null,
            'last_on' => $states[0]['calendar']['schedule']['last_on'] ?? null,
            'end_exclusive' => $states[0]['calendar']['schedule']['end_exclusive'] ?? null];
        $digest = Shape::digest([$public, $input, $settings, $revisions, $methods, $address ? CustomerRecords::version($address) : null]);

        return compact('public', 'expires', 'digest', 'states', 'address', 'area', 'methods', 'settings');
    }
}
