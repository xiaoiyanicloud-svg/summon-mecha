<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 国际价目。以本区供应项串行审核，价格不得脱离本次上架与仓源。 */
final class PriceBook
{
    private static function requireIntl(object $market): void
    {
        Guard::check($market->runtime_region === 'INTL' && RegionalModules::installed('market.prices'), 503, 'FEATURE_DISABLED');
    }

    private static function lockOffer(object $market, string $ref): array
    {
        Shape::valid(Shape::uuid($ref));
        $scope = ['market_id' => $market->id, 'ref' => $ref];
        $id = DB::table('market_offers')->where($scope)->value('listing_id');
        $listing = DB::table('site_listings')->where(['id' => $id, 'market_id' => $market->id])->sharedLock()->first();
        $offer = DB::table('market_offers')->where($scope)->lockForUpdate()->first();
        Guard::check($offer && $listing && $offer->listing_id === $listing->id && $offer->ref === $ref, 404, 'NOT_FOUND');
        Guard::check($offer->price_source === 'regional' && ($listing->status === 'draft' && $offer->state === 'ready'
            || $listing->status === 'published' && $offer->state === 'active'), 409, 'STATE_CONFLICT');

        return [$listing, $offer];
    }

    private static function binding(object $offer): int
    {
        $decision = DB::table('listing_decisions')->where(['listing_id' => $offer->listing_id,
            'market_id' => $offer->market_id, 'action' => 'create'])->orderByDesc('version')->sharedLock()->first();
        Guard::check($decision !== null, 409, 'VERSION_CONFLICT');

        return $decision->version;
    }

    private static function latest(int $id, string $tier): int
    {
        return (int) DB::table('offer_prices')->where(['offer_id' => $id, 'tier' => $tier])
            ->orderByDesc('version')->sharedLock()->value('version');
    }

    private static function payload(object $review, object $offer): array
    {
        $doc = json_decode($review->payload, true, 10, JSON_THROW_ON_ERROR);
        Guard::check($review->market_id === $offer->market_id && $review->offer_id === $offer->id
            && $review->source_id === $offer->source_id && $review->binding_version === self::binding($offer)
            && $doc['approval_ref'] === $review->ref
            && hash_equals($review->digest, Shape::digest([$offer->ref, $review->source_id, $review->binding_version,
                $review->market_id, $review->prepared_by, $doc])), 409, 'VERSION_CONFLICT');

        return $doc;
    }

    public static function record(AdminAccess $actor, object $market, string $mode, array $data): array
    {
        self::requireIntl($market);
        $now = PartnerRules::now();
        if ($mode === 'stop_price') {
            // 关闭新增价格和移除正式条款之后，仍允许逐份撤销。旧单和审批证据不删除。
            Shape::fields($data, ['approval_ref']);
            Shape::valid(Shape::uuid($data['approval_ref']));
            $table = DB::table('offer_price_reviews')->where(['market_id' => $market->id, 'ref' => $data['approval_ref']]);
            $id = (clone $table)->value('offer_id');
            Guard::check(DB::table('market_offers')->where(['market_id' => $market->id, 'id' => $id])
                ->lockForUpdate()->first() !== null, 404, 'NOT_FOUND');
            $row = $table->lockForUpdate()->first();
            Guard::check($row && $row->offer_id === $id && in_array($row->status, ['pending', 'published'], true),
                409, 'STATE_CONFLICT');
            $table->update(['status' => 'revoked', 'updated_at' => $now]);
            DB::table('offer_prices')->where(['review_id' => $row->id, 'offer_id' => $id])
                ->update(['state' => 'revoked', 'updated_at' => $now]);

            return ['ref' => $row->ref, 'status' => 'revoked'];
        }
        Shape::fields($data, ['offer_ref', 'document']);
        Shape::valid(is_string($data['offer_ref']) && is_array($data['document']));
        $policy = PricingTerms::policy($market);
        Guard::check($policy && ($policy['write'] ?? false) === true, 503, 'FEATURE_DISABLED');
        [$listing, $offer] = self::lockOffer($market, $data['offer_ref']);
        $doc = $data['document'];
        $values = PricingTerms::check($market, $listing->flow, $doc, $policy);
        Guard::check($doc['version'] === self::latest($offer->id, $doc['tier']) && $values['valid_to'] > $now,
            409, 'VERSION_CONFLICT');
        $binding = self::binding($offer);
        $pending = ['market_id' => $market->id, 'offer_id' => $offer->id, 'binding_version' => $binding, 'status' => 'pending'];
        Guard::check(! DB::table('offer_price_reviews')->where($pending)->orWhere('ref', $doc['approval_ref'])
            ->lockForUpdate()->first(['id']), 409, 'STATE_CONFLICT');
        DB::table('offer_price_reviews')->insert(['market_id' => $market->id, 'ref' => $doc['approval_ref'],
            'offer_id' => $offer->id, 'source_id' => $offer->source_id, 'binding_version' => $binding,
            'prepared_by' => $actor->subject, 'payload' => Shape::encode($doc), 'status' => 'pending',
            'digest' => Shape::digest([$offer->ref, $offer->source_id, $binding, $market->id, $actor->subject, $doc]),
            'created_at' => $now, 'updated_at' => $now]);

        return ['ref' => $doc['approval_ref'], 'status' => 'pending'];
    }

    public static function publish(AdminAccess $actor, object $market, string $ref, array $doc, string $requestId): array
    {
        self::requireIntl($market);
        $policy = PricingTerms::policy($market, $actor->installation);
        Guard::check($policy && ($policy['write'] ?? false) === true, 503, 'FEATURE_DISABLED');
        [$listing, $offer] = self::lockOffer($market, $ref);
        $values = PricingTerms::check($market, $listing->flow, $doc, $policy);
        $review = DB::table('offer_price_reviews')->where(['market_id' => $market->id, 'offer_id' => $offer->id,
            'ref' => $doc['approval_ref']])->lockForUpdate()->first();
        Guard::check($review !== null, 404, 'NOT_FOUND');
        Guard::check($review->prepared_by !== $actor->subject);
        Guard::check($review->status === 'pending' && hash_equals(Shape::digest(self::payload($review, $offer)), Shape::digest($doc))
            && self::latest($offer->id, $doc['tier']) === $doc['version'], 409, 'VERSION_CONFLICT');
        $product = MarketProduct::verify($market, $listing);
        SupplySource::offer($actor->installation, $market, $listing, $product, $offer);
        $now = PartnerRules::now();
        Guard::check($values['valid_to'] > $now, 409, 'VERSION_CONFLICT');
        Guard::check(! DB::table('offer_prices')->where(['offer_id' => $offer->id, 'tier' => $doc['tier'],
            'state' => 'approved', 'binding_version' => $review->binding_version])
            ->where('valid_from', '<', $values['valid_to'])
            ->where(static fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $values['valid_from']))
            ->lockForUpdate()->first(), 409, 'PRICE_OVERLAP');
        $priceRef = (string) Str::uuid();
        DB::table('offer_prices')->insert($values + ['ref' => $priceRef, 'offer_id' => $offer->id, 'review_id' => $review->id,
            'binding_version' => $review->binding_version, 'source_id' => $offer->source_id, 'approved_by' => $actor->adminId,
            'state' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('offer_price_reviews')->where('id', $review->id)->update(['status' => 'published', 'updated_at' => $now]);
        AdminAudit::append($actor->subject, $market->code, 'pricing.write', 'offer_price', $priceRef,
            'success', null, $requestId, ['version' => $values['version']]);

        return ['ref' => $priceRef, 'offer_ref' => $ref, 'listing_ref' => $listing->ref, 'version' => $values['version'],
            'status' => 'approved'];
    }

    public static function pending(object $market, object $offer, AdminAccess $actor): ?array
    {
        self::requireIntl($market);
        $review = DB::table('offer_price_reviews')->where(['market_id' => $market->id, 'offer_id' => $offer->id,
            'source_id' => $offer->source_id, 'binding_version' => self::binding($offer), 'status' => 'pending'])
            ->sharedLock()->first();
        if (! $review || $actor->subject === $review->prepared_by) {
            return null;
        }
        $doc = self::payload($review, $offer);
        $policy = PricingTerms::policy($market, $actor->installation);
        if (! $policy || $doc['terms_ref'] !== $policy['terms_ref']
            || PartnerRules::date($doc['valid_to']) <= PartnerRules::now()) {
            return null;
        }

        return $doc;
    }

    /** 仅供已验本区商品与供给的调用方在同一事务内读取。失去条款或任一事实退回询价。 */
    public static function current(object $market, object $listing, object $offer, string $tier = 'standard',
        ?AdminAccess $actor = null, int $quantity = 1, int $days = 1, ?int $plan = null): array
    {
        $fallback = PricingTerms::inquiry($listing->flow);
        Guard::check(DB::transactionLevel() > 0 && $market->id === $listing->market_id && $offer->market_id === $market->id
            && $offer->listing_id === $listing->id && preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $tier));
        if ($offer->state !== 'active' && ! ($actor && $offer->state === 'ready')) {
            return $fallback;
        }
        $policy = PricingTerms::policy($market, $actor?->installation);
        if (! $policy) {
            return $fallback;
        }
        if ($market->runtime_region === 'CN') {
            return $tier === 'standard' && $offer->price_source === 'domestic'
                ? DomesticPrice::read($market, $listing, $offer, $policy, $quantity, $days, $plan)
                : $fallback;
        }
        if ($offer->price_source !== 'regional' || $plan !== null || ! RegionalModules::installed('market.prices')) {
            return $fallback;
        }
        $stamp = PartnerRules::now();
        $rows = DB::table('offer_prices')->where(['offer_id' => $offer->id, 'tier' => $tier, 'state' => 'approved',
            'source_id' => $offer->source_id, 'binding_version' => self::binding($offer)])
            ->where('valid_from', '<=', $stamp)->where('valid_to', '>', $stamp)->limit(2)->sharedLock()->get();
        if (count($rows) !== 1) {
            return $fallback;
        }
        $price = $rows->first();
        $review = DB::table('offer_price_reviews')->where('id', $price->review_id)->sharedLock()->first();
        if (! $review || $review->status !== 'published' || $price->terms_ref !== $policy['terms_ref']) {
            return $fallback;
        }
        try {
            $doc = self::payload($review, $offer);
            $values = PricingTerms::check($market, $listing->flow, $doc, $policy);
            foreach ($values as $key => $expected) {
                $actual = match ($key) {
                    'terms' => Shape::encode(json_decode($price->terms, true, 8, JSON_THROW_ON_ERROR)),
                    'valid_from', 'valid_to' => substr($price->{$key}, 0, 19),
                    default => $price->{$key},
                };
                Guard::check($expected === $actual, 409, 'VERSION_CONFLICT');
            }

            if ($doc['price']['kind'] === 'transaction') {
                \Webkul\Shop\Services\Pc\International\LocalMoney::line($market, $doc['price'], $quantity, $days);
            }

            return $doc['price'];
        } catch (Guard|\JsonException) {
            return $fallback;
        }
    }
}
