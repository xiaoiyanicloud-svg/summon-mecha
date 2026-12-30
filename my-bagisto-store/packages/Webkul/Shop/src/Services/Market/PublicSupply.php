<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\CatalogAuthority;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 公开目录、试算和正式操作使用同一可见边界，绝不按语言寻找另一市场。 */
final class PublicSupply
{
    public function __construct(private RegionRuntime $runtime, private MarketDirectory $directory) {}

    public function market(string $code, string $switch = 'PC_AVAILABILITY_MARKETS'): object
    {
        Guard::check(DB::transactionLevel() > 0 && in_array($code, explode(',', (string) getenv($switch, true)), true)
            && RegionalModules::installed('market.listings'), 503, 'FEATURE_DISABLED');
        $row = PartnerRules::market($this->runtime, $code);
        $public = $this->directory->find($code);
        Guard::check($public && $row->status === 'published' && $row->id === $public->id
            && $row->channel_id === $public->channel_id, 404, 'MARKET_UNKNOWN');

        return $row;
    }

    public function active(object $market, ?string $flow = null): Builder
    {
        $at = PartnerRules::now();
        $rows = DB::table('site_listings')->where('market_id', $market->id)->where('channel_id', $market->channel_id)
            ->where('status', 'published')->where('live_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('live_to')->orWhere('live_to', '>', $at));
        if ($flow !== null) {
            Shape::valid(in_array($flow, MarketDirectory::FLOWS, true));
            $rows->where('flow', $flow);
        }

        return $rows;
    }

    public function visible(object $market, object $row): array
    {
        Guard::check(in_array('display', $this->directory->features($market)[$row->flow] ?? [], true), 404, 'NOT_FOUND');
        try {
            return MarketProduct::verify($market, $row);
        } catch (Guard $e) {
            throw new Guard(404, 'NOT_FOUND');
        }
    }

    public function listing(object $market, string $publicId, string $flow): array
    {
        Shape::valid(Shape::uuid($publicId));
        $link = DB::table('local_catalog_links')->where(['public_ref' => $publicId, 'local_kind' => 'product'])->value('id');
        $rows = $this->active($market, $flow)->where('link_id', $link)->limit(2)->sharedLock()->get();
        Guard::check($link && count($rows) === 1, 404, 'NOT_FOUND');
        $product = $this->visible($market, $rows[0]);
        Guard::check($product['link']->public_ref === $publicId, 404, 'NOT_FOUND');

        return [$rows[0], $product];
    }

    public function permits(object $market, array $product, string $usage): bool
    {
        $item = $product['item'];
        if ($item['origin'] === 'local_only') {
            return true;
        }
        try {
            $row = DB::table('master_releases')->where('master_uuid', $item['master_uuid'])->orderByDesc('version')->sharedLock()->first();
            if (! $row || $row->version !== $item['release_version'] || $row->action !== 'publish'
                || ! hash_equals($row->digest, $item['digest'])) {
                return false;
            }
            $body = Shape::normalize(json_decode($row->payload, true, 12, JSON_THROW_ON_ERROR));
            if (RegionalModules::installed('catalog.consumer')) {
                CatalogAuthority::authorize($item['master_uuid'], $item['release_version'], $item['digest'], $usage);
            }

            return hash_equals($row->digest, Shape::digest($body))
                && Shape::permits($body, $market->runtime_region, $usage, gmdate('Y-m-d\TH:i:s\Z'));
        } catch (Guard $error) {
            return false;
        }
    }

    public static function policy(object $market, string $flow, string $payment = ''): ?array
    {
        $config = json_decode((string) getenv('PC_SALES_POLICY', true), true, 10);
        $p = $config[$market->code][$flow] ?? null;
        if (! is_array($p) || ($p['enabled'] ?? null) !== true || ($p['region'] ?? null) !== $market->runtime_region
            || ($p['currency'] ?? null) !== $market->currency || ! Shape::uuid($p['approval_ref'] ?? null)
            || ! is_int($p['revision'] ?? null) || $p['revision'] < 1 || ! is_array($p['methods'] ?? null)
            || ! is_string($p['valid_until'] ?? null) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $p['valid_until'])
            || PartnerRules::date($p['valid_until']) <= PartnerRules::now() || ! in_array($flow, ['buy', 'parts', 'rent', 'skills'], true)) {
            return null;
        }
        $methods = [];
        foreach ($p['methods'] as $key => $method) {
            if (is_string($key) && preg_match('/^[a-z][a-z0-9_-]{1,39}$/D', $key)
                && ($method['enabled'] ?? false) === true && Shape::uuid($method['approval_ref'] ?? null)
                && in_array($method['kind'] ?? '', ['domestic', 'review', 'provider'], true)
                && ($market->runtime_region === 'CN') === ($method['kind'] === 'domestic')) {
                $methods[$key] = $method;
            }
        }
        $p['methods'] = $methods;

        return $methods && ($payment === '' || isset($methods[$payment])) ? $p : null;
    }
}
