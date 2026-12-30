<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MarketDirectory
{
    public const FLOWS = ['rent', 'buy', 'skills', 'develop', 'parts', 'support'];

    public function __construct(private Deployment $deployment) {}

    private function markets(): Builder
    {
        $map = $this->deployment->markets();

        return DB::table('business_markets as m')
            ->join('channels as c', 'c.id', '=', 'm.channel_id')
            ->join('channel_currencies as cc', 'cc.channel_id', '=', 'c.id')
            ->join('currencies as u', 'u.id', '=', 'cc.currency_id')
            ->whereColumn('u.code', 'm.currency')
            ->whereIn('m.code', array_keys($map))
            ->whereIn('m.status', ['published', 'paused'])
            ->select(['m.*', 'c.code as channel_code', 'u.code as channel_currency']);
    }

    private function validMarket(object $market, ?string $channel): bool
    {
        return $channel !== null && $market->channel_code === $channel
            && in_array($market->status, ['published', 'paused'], true)
            && preg_match('/^[A-Z]{2}$/D', $market->country)
            && $market->currency === $market->channel_currency
            && $this->deployment->acceptsCurrency($market->currency, (int) $market->exponent)
            && (int) $market->policy_rev > 0
            && in_array($market->timezone, DateTimeZone::listIdentifiers(), true);
    }

    public function find(string $code): ?object
    {
        $expected = $this->deployment->markets()[$code] ?? null;
        if (! $expected) {
            return null;
        }
        $market = $this->markets()->where('m.code', $code)->first();

        return $market && $market->code === $code && $this->validMarket($market, $expected) ? $market : null;
    }

    public function published(string $locale): array
    {
        $map = $this->deployment->markets();
        $result = [];
        foreach ($this->markets()->where('m.status', 'published')->orderBy('m.code')->get() as $market) {
            if ($market->status !== 'published' || ! $this->validMarket($market, $map[$market->code] ?? null)) {
                continue;
            }
            $result[] = [
                'code' => $market->code, 'label' => $this->label($market, $locale),
                'country' => $market->country, 'location_required' => true,
                'features' => $this->features($market),
            ];
        }

        return $result;
    }

    public function areas(object $market): Builder
    {
        $now = gmdate('Y-m-d H:i:s');

        return DB::table('service_areas')->where('market_id', $market->id)
            ->where('status', 'published')->where('valid_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>', $now));
    }

    public function validArea(object $market, object $area): bool
    {
        return (int) $market->id === (int) $area->market_id && $market->status === 'published'
            && $area->status === 'published' && trim($area->area_code) !== '' && trim($area->area_code) !== '*'
            && in_array($area->timezone, DateTimeZone::listIdentifiers(), true)
            && in_array($area->mode, ['onsite', 'remote', 'shipping'], true);
    }

    public function presentArea(object $market, object $area, string $locale): array
    {
        return [
            'area_ref' => $area->ref, 'label' => $this->label($area, $locale),
            'country' => $market->country, 'subdivision' => $area->subdivision,
            'city' => $area->city_code, 'timezone' => $area->timezone, 'mode' => $area->mode,
        ];
    }

    /** 仅返回已审核的功能上限。实际报价、交易、履约仍须叠加本地供给和权限。 */
    public function features(object $market, ?object $area = null): array
    {
        if ($market->status !== 'published' || ($area && ! $this->validArea($market, $area))) {
            return [];
        }
        return self::approvedFeatures($market, $area, $this->deployment->permitsFeature(...));
    }

    public static function approvedFeatures(object $market, ?object $area, callable $permit, bool $lock = false): array
    {
        if ($market->status !== 'published' || ($area && ($market->id !== $area->market_id || $area->status !== 'published'))) {
            return [];
        }
        $now = gmdate('Y-m-d H:i:s');
        $layers = $area ? ['*', $area->area_code] : ['*'];
        $rows = DB::table('market_features')->where('market_id', $market->id)
            ->where('entry', 'pc')->whereIn('area_key', $layers)
            ->where('effective_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->whereIn('flow', self::FLOWS)->whereIn('feature', ['display', 'consult', 'quote', 'order', 'fulfill'])
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get(['entry', 'area_key', 'flow', 'feature', 'enabled', 'value']);
        $flags = [];
        foreach ($rows as $row) {
            // MySQL 默认排序规则忽略大小写，授权键还要逐字匹配。
            if ($row->entry !== 'pc' || ! in_array($row->area_key, $layers, true)
                || ! in_array($row->flow, self::FLOWS, true)
                || ! in_array($row->feature, ['display', 'consult', 'quote', 'order', 'fulfill'], true)
                || ! $permit($row->flow, $row->feature)
                || json_decode((string) $row->value, true) !== ['schema' => 1]
                || (! $market->seller_org_ref && in_array($row->feature, ['order', 'fulfill'], true))) {
                continue;
            }
            $flags[$row->flow][$row->feature][$row->area_key] = (int) $row->enabled === 1;
        }
        $result = [];
        foreach ($flags as $flow => $features) {
            foreach ($features as $name => $set) {
                if (count($set) === count($layers) && ! in_array(false, $set, true)) {
                    $result[$flow][] = $name;
                }
            }
        }

        ksort($result);
        foreach ($result as $flow => $items) {
            sort($result[$flow]);
        }

        return $result;
    }

    private function label(object $row, string $locale): string
    {
        $labels = json_decode($row->label_i18n, true, 4, JSON_THROW_ON_ERROR);

        return $labels[$locale] ?? $labels['en'] ?? $labels['zh'] ?? '';
    }
}
