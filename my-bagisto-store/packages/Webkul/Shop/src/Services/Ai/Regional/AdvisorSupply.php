<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Catalog\PublicCatalog;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Market\PricingTerms;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdvisorSupply
{
    public function __construct(private PublicCatalog $catalog, private Availability $supply) {}

    public static function selection(array $input, array $state, array $previous, bool $moved): ?array
    {
        $chosen = $input['selection'] ?? null;
        $reset = $moved || $state['location_required'] || in_array('candidateOptions', $state['invalidated'], true);
        if (! $chosen) {
            return $reset ? null : ($previous['selection'] ?? null);
        }
        Shape::valid(is_array($chosen) && ! array_diff(array_keys($chosen), ['public_id', 'variant_ref', 'offer_ref'])
            && Shape::uuid($chosen['public_id'] ?? null));
        foreach ($chosen as $ref) {
            Shape::valid(Shape::uuid($ref));
        }

        return $chosen;
    }

    private static function manual(string $why): array
    {
        return ['status' => 'unverified', 'cards' => [], 'reason_codes' => [$why]];
    }

    public function lookup(object $market, ?object $area, string $flow, array $state, array $grants): array
    {
        $facts = $state['confirmed'];
        if (! $area || $state['location_required']) {
            return self::manual('ASK_LOCATION');
        }
        if (! isset($grants['supply.lookup']) || ! in_array($flow, MarketDirectory::FLOWS, true)
            || $state['conflicts'] || $state['handoff'] || ! empty($state['order_query'])) {
            return self::manual('MANUAL_REVIEW');
        }
        if ($flow === 'rent' && (isset($facts['serviceOnly']) || ($facts['ownership'] ?? '') === 'owned'
            || in_array('rent', $facts['exclusions'] ?? [], true))) {
            return self::manual('RENTAL_EXCLUDED');
        }
        $quantity = $facts['quantity'] ?? null;
        if (! $quantity && in_array($flow, ['rent', 'buy', 'parts'], true)) {
            return self::manual('QUANTITY_REQUIRED');
        }
        $plan = ['flow' => $flow, 'quantity' => $quantity ?? 1, 'mode' => $area->mode, 'area_ref' => $area->ref];
        if ($flow === 'rent') {
            if (empty($facts['durationDays']) || ! preg_match('/^\d{4}-\d\d-\d\d$/D', $facts['rawDate'] ?? '')) {
                return self::manual('DATES_REQUIRED');
            }
            $plan += ['start_on' => $facts['rawDate'], 'duration_days' => $facts['durationDays']];
        }
        if (isset($facts['taskGoal'])) {
            $plan['task_goal'] = $facts['taskGoal'];
        }
        if (isset($facts['firmware'])) {
            $plan['firmware'] = $facts['firmware'];
        }
        $selection = $state['selection'];
        $model = trim($facts['model'] ?? '');
        try {
            if (! $selection) {
                if ($model === '' || mb_strlen($model) > 80) {
                    return self::manual('MODEL_REQUIRED');
                }
                $match = $this->catalog->read(request(), $market->code, 'products',
                    ['flow' => $flow, 'q' => $model, 'area_ref' => $area->ref, 'limit' => 2]);
                if (count($match['items']) !== 1) {
                    return self::manual('SELECT_PRODUCT');
                }
                $selection = ['public_id' => $match['items'][0]['public_id']];
            }
            $detail = $this->catalog->read(request(), $market->code, 'detail', ['flow' => $flow, 'area_ref' => $area->ref], $selection['public_id']);
            if (! in_array($flow, $detail['flows'], true) || ($model !== ''
                && ! preg_match('/(?<![a-z0-9_.-])'.preg_quote($model, '/').'(?![a-z0-9_.-])/iu', $detail['title']))) {
                return self::manual('MODEL_MISMATCH');
            }
            $context = $this->supply->assess($market->code, $selection + ['plan' => $plan]);
            $source = $context['facts'] ?? null;
            $view = Availability::projection($context);
            $expires = $view['expires_at'];
            if (! in_array($view['decision'], ['CHECKOUT', 'QUOTE'], true) || ! $source
                || $view['area_ref'] !== $area->ref || $view['timezone'] !== $area->timezone || ! $view['offer_ref']
                || ! $view['variant_ref'] || ! $source['partner']->ref || $source['cap']->area_id !== $area->id
                || ($context['stock']['status'] ?? null) !== 'available' || $source['authority']['max_units'] < $plan['quantity']
                || $expires <= gmdate('Y-m-d\TH:i:s\Z')
                || ($flow === 'rent' && (empty($context['calendar']['evidence']) || $view['start_on'] !== $plan['start_on']))) {
                return self::manual($view['reason_codes'][0] ?? 'MANUAL_REVIEW');
            }
            $price = $view['price'];
            if ($price && ($price['unit'] !== PricingTerms::unit($flow)
                || ($price['money'] && ($price['money']['currency'] !== $market->currency
                    || (int) $price['money']['exponent'] !== (int) $market->exponent)))) {
                return self::manual('PRICE_REVIEW');
            }
            $card = ['public_id' => $selection['public_id'], 'title' => $detail['title'], 'flow' => $flow,
                'quantity' => $plan['quantity'], 'duration_days' => $plan['duration_days'] ?? null, 'mode' => $area->mode,
                'catalog_version' => $detail['catalog_rev'], 'provider_checked' => true, 'reserved' => false] + $view;

            return ['status' => $view['decision'] === 'CHECKOUT' ? 'checked' : 'quote_only',
                'cards' => [$card], 'reason_codes' => $view['reason_codes']];
        } catch (Guard|\JsonException|\Illuminate\Contracts\Encryption\DecryptException) {
            return self::manual('LOCAL_SUPPLY_UNVERIFIED');
        }
    }
}
