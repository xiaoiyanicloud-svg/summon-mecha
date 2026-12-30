<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionRuntime;

final class Availability
{
    private const ACTIONS = [
        'ASK_LOCATION' => ['ask_area'], 'INFO_ONLY' => [], 'UNAVAILABLE' => [],
        'INQUIRY' => ['inquire'], 'QUOTE' => ['request_quote'], 'CHECKOUT' => ['preview'],
    ];

    public function __construct(private PublicSupply $supply, private MarketDirectory $directory, private RegionRuntime $runtime) {}

    public static function plan(array $plan): array
    {
        Shape::valid(! array_diff(array_keys($plan), ['flow', 'area_ref', 'mode', 'quantity', 'start_on', 'duration_days',
            'device_ref', 'model_ref', 'firmware', 'task_goal']) && in_array($plan['flow'] ?? null, MarketDirectory::FLOWS, true)
            && in_array($plan['mode'] ?? null, ['onsite', 'shipping', 'remote'], true)
            && is_int($plan['quantity'] ?? null) && $plan['quantity'] > 0 && $plan['quantity'] <= 100000);
        foreach (['area_ref', 'device_ref', 'model_ref'] as $key) {
            Shape::valid(! isset($plan[$key]) || Shape::uuid($plan[$key]));
        }
        foreach (['firmware', 'task_goal'] as $key) {
            Shape::valid(! isset($plan[$key]) || (is_string($plan[$key]) && mb_strlen($plan[$key]) <= ($key === 'firmware' ? 100 : 2000)
                && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $plan[$key])));
        }
        Shape::valid(isset($plan['start_on']) === isset($plan['duration_days']));
        if (isset($plan['start_on'])) {
            Shape::valid(is_string($plan['start_on']) && is_int($plan['duration_days'])
                && in_array($plan['flow'], ['rent', 'support', 'develop'], true));
            RentalWindow::days('UTC', $plan['start_on'], $plan['duration_days']);
        }

        return $plan;
    }

    public function assess(string $code, array $request, string $method = '', ?int $skillOwner = null): array
    {
        Shape::valid(! array_diff(array_keys($request), ['public_id', 'variant_ref', 'offer_ref', 'plan'])
            && Shape::uuid($request['public_id'] ?? null) && is_array($request['plan'] ?? null));
        foreach (['variant_ref', 'offer_ref'] as $field) {
            Shape::valid(! isset($request[$field]) || Shape::uuid($request[$field]));
        }
        $plan = self::plan($request['plan']);
        $flow = $plan['flow'];
        $market = $this->supply->market($code);
        [$listing, $product] = $this->supply->listing($market, $request['public_id'], $flow);
        $base = compact('market', 'listing', 'product', 'plan');
        $query = DB::table('market_offers as o')
            ->join('market_supply_sources as s', 's.id', '=', 'o.source_id')
            ->join('partner_capabilities as c', 'c.id', '=', 'o.capability_id')
            ->where(['o.market_id' => $market->id, 's.market_id' => $market->id, 'c.market_id' => $market->id,
                'o.listing_id' => $listing->id, 'o.state' => 'active', 'c.flow' => $flow])
            ->select(['o.*', 's.sku_ref', 'c.area_id']);
        if (isset($request['variant_ref'])) {
            $query->where('s.sku_ref', $request['variant_ref']);
        }
        if (isset($request['offer_ref'])) {
            $query->where('o.ref', $request['offer_ref']);
        }
        if (isset($request['offer_ref']) || isset($request['variant_ref'])) {
            Guard::check((clone $query)->first() !== null, 404, 'NOT_FOUND');
        }
        if (! isset($plan['area_ref'])) {
            return $this->result($base, 'ASK_LOCATION', 'AREA_REQUIRED', ['area_ref']);
        }
        $area = PartnerRules::area($market->id, $plan['area_ref'], $plan['mode']);
        Guard::check($this->directory->validArea($market, $area), 404, 'NOT_FOUND');
        $limit = MarketCeiling::read($market, $area, $flow);
        $base += ['area' => $area] + $limit;
        if (! $limit['ceiling']) {
            return $this->result($base, 'UNAVAILABLE', 'AREA_UNSERVED');
        }
        if ($limit['ceiling'] === 'display') {
            return $this->result($base, 'INFO_ONLY', 'DISPLAY_ONLY');
        }
        if ($flow !== 'parts' && isset($plan['model_ref']) && $product['model'] !== $plan['model_ref']) {
            return $this->result($base, 'UNAVAILABLE', 'MODEL_MISMATCH');
        }
        $offers = $query->where(['c.area_id' => $area->id, 'o.service_mode' => $plan['mode']])->orderBy('o.id')
            ->limit(65)->sharedLock()->get();
        if (count($offers) > 64) {
            return $this->result($base, 'INQUIRY', 'SELECT_VARIANT', ['variant_ref']);
        }
        $choices = [];
        foreach ($offers as $offer) {
            try {
                $facts = SupplySource::offer($this->runtime, $market, $listing, $product, $offer);
            } catch (Guard $error) {
                if ($error->status >= 500) {
                    throw $error;
                }
                continue;
            }
            $choices[] = $base + compact('offer', 'facts');
        }
        if (! $choices) {
            return $this->result($base, 'UNAVAILABLE', 'NO_LOCAL_SUPPLY');
        }
        if (count($choices) !== 1) {
            return $this->result($base, 'INQUIRY', 'SELECT_OFFER', ['offer_ref']);
        }

        return $this->evaluate($choices[0], $method, $skillOwner);
    }

    private function evaluate(array $state, string $method, ?int $skillOwner): array
    {
        $market = $state['market'];
        $listing = $state['listing'];
        $product = $state['product'];
        $facts = $state['facts'];
        $plan = $state['plan'];
        $flow = $plan['flow'];
        $units = $plan['quantity'];
        $days = $plan['duration_days'] ?? 1;
        $limit = $state['ceiling'];
        $quote = in_array($limit, ['quote', 'trade', 'full'], true);
        if ($units > $facts['authority']['max_units']) {
            return $this->result($state, 'INQUIRY', 'CAPACITY_REVIEW');
        }
        if (! $this->supply->permits($market, $product, 'sale')) {
            return $this->result($state, 'INFO_ONLY', 'DISPLAY_ONLY');
        }
        try {
            $stock = StockSource::inspect($market, $product, $facts, $units);
        } catch (Guard $error) {
            return $this->result($state, 'INQUIRY', 'RESOURCE_CHECK');
        }
        $state['stock'] = $stock;
        if ($stock['paused'] || $stock['status'] === 'insufficient') {
            return $this->result($state, 'UNAVAILABLE', $stock['paused'] ? 'RESOURCE_PAUSED' : 'INSUFFICIENT_STOCK');
        }
        if ($stock['status'] === 'unverified') {
            return $this->result($state, 'INQUIRY', 'RESOURCE_CHECK');
        }
        if (! $this->supply->permits($market, $product, 'delivery')) {
            return $this->result($state, 'INQUIRY', 'DELIVERY_REVIEW');
        }
        if ($flow === 'skills') {
            if (! $skillOwner || ! isset($plan['device_ref'])) {
                return $this->result($state, 'INQUIRY', 'LICENSE_REVIEW', ['device_ref']);
            }
            try {
                $state['skill'] = \Webkul\Shop\Services\Pc\Skills\SkillPurchase::validate($market, $skillOwner, $state);
            } catch (Guard $e) {
                return $this->result($state, 'INQUIRY', 'LICENSE_REVIEW');
            }
        }
        $price = PriceBook::current($market, $listing, $state['offer'], 'standard', null, $units, $days);
        $state['price'] = $price;
        if ($flow === 'rent') {
            if (! isset($plan['start_on'])) {
                return $this->result($state, 'INQUIRY', 'DATES_REQUIRED', ['start_on', 'duration_days']);
            }
            try {
                $state['calendar'] = MarketCalendar::inspect($market, $facts, $plan['start_on'], $days, $units);
            } catch (Guard $error) {
                if ($error->status === 422) {
                    throw $error;
                }
                unset($state['price']);

                return $this->result($state, 'INQUIRY', 'SCHEDULE_UNVERIFIED', ['schedule']);
            }
        }
        if (in_array($flow, ['develop', 'support'], true)) {
            return $this->result($state, $quote ? 'QUOTE' : 'INQUIRY', 'PROJECT_REVIEW',
                empty($plan['task_goal']) ? ['task_goal'] : []);
        }
        if ($price['kind'] !== 'transaction') {
            return $this->result($state, $quote ? 'QUOTE' : 'INQUIRY', 'PRICE_REVIEW');
        }
        $policy = PublicSupply::policy($market, $flow, $method);
        if (! in_array($limit, ['trade', 'full'], true) || ! $policy || ($policy['delivery_verified'] ?? null) !== true) {
            return $this->result($state, $quote ? 'QUOTE' : 'INQUIRY', 'SALES_REVIEW');
        }
        if (in_array($flow, ['buy', 'parts'], true) && DB::table('scene_resources')
            ->where('product_id', $listing->product_id)->sharedLock()->first(['id'])) {
            return $this->result($state, 'INQUIRY', 'SHARED_RESOURCE');
        }
        if ($flow === 'parts' && ($policy['compatible_models'][$state['offer']->sku_ref] ?? '') !== ($plan['model_ref'] ?? null)) {
            return $this->result($state, 'INQUIRY', 'COMPATIBILITY_REQUIRED', ['model_ref']);
        }
        try {
            $state['totals'] = $market->runtime_region === 'INTL'
                ? \Webkul\Shop\Services\Pc\International\LocalMoney::line($market, $price, $units, $days)
                : PricingTerms::totals($price, $units, $days);
        } catch (Guard $e) {
            if ($market->runtime_region !== 'INTL') {
                throw $e;
            }

            return $this->result($state, $quote ? 'QUOTE' : 'INQUIRY', 'PRICE_REVIEW');
        }
        if ($market->runtime_region === 'INTL') {
            $contract = \Webkul\Shop\Services\Pc\International\MarketContract::policy($market, $flow);
            $methods = $contract && $contract['seller_ref'] === $state['offer']->seller_key
                ? \Webkul\Shop\Services\Pc\International\MarketContract::methods($market, $contract, $policy['methods']) : [];
            if (! $methods || ($method !== '' && ! isset($methods[$method]))) {
                return $this->result($state, $quote ? 'QUOTE' : 'INQUIRY', 'SALES_REVIEW');
            }
            $policy['methods'] = array_intersect_key($policy['methods'], $methods);
            $policy['contract_revision'] = Shape::digest([$contract, $methods]);
        }
        $state['policy'] = $policy;

        return $this->result($state, 'CHECKOUT', 'SUPPLY_VERIFIED');
    }

    /** 对外只投影同一事务中的快照。没有用于跨请求或跨主体的缓存。 */
    public static function projection(array $state): array
    {
        return $state['decision'] + ['area_ref' => $state['area']->ref ?? null,
            'timezone' => $state['area']->timezone ?? null, 'start_on' => $state['calendar']['schedule']['start_on'] ?? null,
            'last_on' => $state['calendar']['schedule']['last_on'] ?? null,
            'totals' => $state['decision']['decision'] === 'CHECKOUT' ? ($state['totals'] ?? null) : null,
            'end_exclusive' => $state['calendar']['schedule']['end_exclusive'] ?? null,
            'variant_ref' => $state['offer']->sku_ref ?? null];
    }

    public static function requireFresh(array $state, string $expected, string $expires): void
    {
        Guard::check(preg_match('/^[0-9a-f]{64}$/D', $expected) && hash_equals($state['decision']['evidence_rev'], $expected)
            && PartnerRules::date($expires) > PartnerRules::now()
            && PartnerRules::date($state['decision']['expires_at']) > PartnerRules::now(), 409, 'RECONFIRM_REQUIRED');
    }

    private function result(array $state, string $decision, string $reason, array $missing = []): array
    {
        $market = $state['market'];
        $offer = $state['offer'] ?? null;
        $listing = $state['listing'];
        $product = $state['product'];
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $end = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
        foreach ([$state['area']->valid_to ?? null, $state['facts']['authority']['valid_to'] ?? null, $state['facts']['source']->valid_until ?? null,
            $state['price']['valid_until'] ?? null, $listing->live_to, $state['policy']['valid_until'] ?? null] as $until) {
            if ($until) {
                $end = min($end, PartnerRules::iso($until));
            }
        }
        $revision = Shape::digest([$market->runtime_region, $market->code, $market->policy_rev, $listing->ref,
            $listing->release_rev, $listing->row_version, $product['review']->digest, $state['plan'], $offer->ref ?? null,
            $state['ceiling'] ?? null, $state['area']->timezone ?? null, $state['area']->valid_to ?? null,
            $state['facts']['cap']->evidence_ref ?? null, $state['facts']['source']->evidence_ref ?? null,
            $state['facts']['source']->valid_until ?? null, $state['facts']['authority'] ?? null, $state['stock'] ?? null, $state['price'] ?? null,
            $state['calendar']['evidence'] ?? null, $state['policy'] ?? null, ...array_values($state['skill'] ?? []), $decision, $reason]);
        $visiblePrice = $state['price'] ?? null;
        if ($decision !== 'CHECKOUT' && ($visiblePrice['kind'] ?? null) === 'transaction') {
            $visiblePrice = null;
        }
        $state['decision'] = ['decision' => $decision, 'reason_codes' => [$reason], 'allowed_actions' => self::ACTIONS[$decision],
            'offer_ref' => $offer->ref ?? null, 'price' => $visiblePrice, 'evidence_rev' => $revision,
            'checked_at' => $now, 'expires_at' => $end, 'missing' => $missing];

        return $state;
    }
}
