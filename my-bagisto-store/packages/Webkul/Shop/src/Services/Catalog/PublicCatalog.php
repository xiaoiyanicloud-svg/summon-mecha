<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Market\PublicSupply;
use Webkul\Shop\Services\Market\SupplySource;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionRuntime;

final class PublicCatalog
{
    public function __construct(private PublicSupply $supply, private MarketDirectory $directory,
        private Availability $availability, private RegionRuntime $runtime) {}

    private function input(string $kind, array $input): void
    {
        $rules = ['flow' => 'sometimes|in:'.implode(',', MarketDirectory::FLOWS)];
        if ($kind === 'products' || $kind === 'detail') {
            $rules['area_ref'] = 'sometimes|uuid';
        }
        if (in_array($kind, ['brands', 'products', 'related'], true)) {
            $rules += ['cursor' => 'sometimes|string|max:2048', 'limit' => 'sometimes|integer|min:1|max:48',
                'q' => 'sometimes|string|max:80', 'sort' => 'sometimes|in:relevance,newest,price_asc,price_desc'];
        }
        if ($kind === 'products' || $kind === 'brands') {
            $rules['category'] = 'sometimes|uuid';
        }
        if ($kind === 'products') {
            $rules['brand'] = 'sometimes|uuid';
        }
        MasterPayload::valid(! array_diff(array_keys($input), array_keys($rules))
            && ! Validator::make($input, $rules)->fails() && (! str_starts_with($input['sort'] ?? '', 'price_') || $kind === 'products'));
    }

    /** 索引只列候选与版本。每个即将公开的条目仍走原上架、映射和许可复核。 */
    private function candidates(object $market, string $locale, array $input, ?string $only): array
    {
        $query = DB::query()->fromSub($this->supply->active($market, $input['flow'] ?? null), 'l')
            ->join('local_catalog_links as k', 'k.id', '=', 'l.link_id')
            ->join('local_catalog_reviews as r', 'r.ref', '=', 'l.review_ref')
            ->join('catalog_localizations as tr', function ($join) {
                $join->on('tr.link_id', '=', 'k.id')->on('tr.market_id', '=', 'l.market_id')
                    ->on('tr.review_ref', '=', 'r.ref')->whereRaw('JSON_CONTAINS(l.translation_refs, JSON_QUOTE(tr.ref))');
            })
            ->where(['k.local_kind' => 'product', 'k.state' => 'unlisted', 'r.state' => 'approved',
                'r.market_key' => $market->code, 'tr.locale' => $locale, 'tr.status' => 'approved'])
            ->whereColumn('r.link_id', 'k.id')->whereColumn('k.local_id', 'l.product_id')
            ->when($only, fn ($q) => $q->where('k.public_ref', $only))
            ->select(['l.*', 'k.public_ref', 'r.proposal', 'r.digest as mapping', 'tr.title', 'tr.digest as content'])
            ->orderBy('l.id');
        $allowed = $this->directory->features($market);
        $items = [];
        $version = hash_init('sha256');
        hash_update($version, $market->policy_rev.'|'.$market->code);
        foreach ($query->cursor() as $row) {
            if (! in_array('display', $allowed[$row->flow] ?? [], true)) {
                continue;
            }
            $proposal = json_decode($row->proposal, true, 8);
            if (! is_array($proposal) || ! hash_equals($row->mapping, MasterPayload::digest($proposal))) {
                continue;
            }
            $item = $proposal['item'];
            $ref = $row->public_ref;
            $items[$ref] ??= ['ref' => $ref, 'title' => $row->title, 'category_id' => $item['category_id'],
                'brand_id' => $item['brand_id'], 'rows' => [], 'rank' => $row->rank, 'live' => $row->live_from];
            $items[$ref]['rank'] = min($items[$ref]['rank'], $row->rank);
            $items[$ref]['live'] = max($items[$ref]['live'], $row->live_from);
            $items[$ref]['rows'][] = $row;
            hash_update($version, implode('/', [$row->ref, $row->row_version, $row->mapping, $row->content, $row->live_from, $row->rank]));
        }
        $facets = CatalogFields::facets($market, $items, $locale);
        hash_update($version, MasterPayload::encode($facets));

        return [$items, $facets, hash_final($version)];
    }

    private function variants(object $market, ?object $area, object $row, array $product, array $body, string $title): array
    {
        if (! $area) {
            return [];
        }
        $labels = array_column($body['variants'] ?? [], 'label', 'variant_ref');
        $offers = DB::table('market_offers')->where(['market_id' => $market->id, 'listing_id' => $row->id,
            'state' => 'active', 'service_mode' => $area->mode])->orderBy('id')->sharedLock()->get();
        $out = [];
        foreach ($offers as $offer) {
            try {
                $facts = SupplySource::offer($this->runtime, $market, $row, $product, $offer);
                if ($facts['area']->id !== $area->id || $facts['ceiling'] === 'display') {
                    continue;
                }
            } catch (Guard $problem) {
                if ($problem->status >= 500) {
                    throw $problem;
                }

                continue;
            }
            $ref = $facts['source']->sku_ref;
            $out[] = ['offer_ref' => $offer->ref, 'variant_ref' => $ref, 'mode' => $offer->service_mode,
                'label' => $labels[$ref] ?? $title, 'flow' => $row->flow, 'named' => isset($labels[$ref])]
                + \Webkul\Shop\Services\Pc\Orders\CheckoutPolicy::options($market, $row->flow, $ref);
        }
        // 多个规格不能让用户在相同名称或未审核的内部 SKU 编码中盲选。
        if (count($out) > 1 && (in_array(false, array_column($out, 'named'), true)
            || count(array_unique(array_column($out, 'label'))) !== count($out))) {
            return [];
        }

        return array_map(static function ($variant) {
            unset($variant['named']);

            return $variant;
        }, $out);
    }

    private function card(object $market, ?object $area, array $item, string $locale, array $facets, bool $detail): ?array
    {
        $flows = $variants = [];
        $translation = null;
        foreach ($item['rows'] as $row) {
            try {
                $product = $this->supply->visible($market, $row);
            } catch (Guard|\JsonException $problem) {
                if ($problem instanceof Guard && $problem->status >= 500) {
                    throw $problem;
                }

                continue;
            }
            $text = $product['translations'][$locale] ?? null;
            if (! $text || $product['link']->public_ref !== $item['ref'] || $text['title'] !== $item['title']
                || ($translation && $translation['body'] !== $text['body'])) {
                continue;
            }
            $translation = $text;
            $flows[] = $row->flow;
            if ($detail) {
                array_push($variants, ...$this->variants($market, $area, $row, $product, $text['body'], $text['title']));
            }
        }
        if (! $flows) {
            return null;
        }
        $body = $translation['body'];
        $card = ['public_id' => $item['ref'], 'title' => $translation['title'], 'kind' => 'model',
            'brand' => $facets['brands'][$item['brand_id']] ?? null, 'category_refs' => array_values($item['path']),
            'media' => array_map(static fn ($m) => ['src' => '/media/pc/'.$m['sha256'], 'type' => $m['type'],
                'alt' => $m['alt'], 'width' => $m['width'], 'height' => $m['height']], $translation['media']),
            'flows' => $flows, 'summary' => mb_substr($body['text'], 0, 140)];
        if ($area && count($flows) === 1 && in_array($market->code, explode(',', (string) getenv('PC_AVAILABILITY_MARKETS', true)), true)) {
            $state = $this->availability->assess($market->code, ['public_id' => $item['ref'],
                'plan' => ['flow' => $flows[0], 'area_ref' => $area->ref, 'mode' => $area->mode, 'quantity' => 1]]);
            $card['availability'] = $state['decision'];
        }
        if ($detail) {
            $card += ['description' => $body['text'], 'specs' => $body['specs'] ?? [], 'variants' => $variants,
                'compatibility' => $body['compatibility'] ?? [], 'public_docs' => [],
                'allowed_actions' => $card['availability']['allowed_actions'] ?? []];
        }

        return $card;
    }

    private function priced(array $items, callable $project, bool $descending): array
    {
        $unit = null;
        $weights = $cards = [];
        foreach ($items as $ref => $item) {
            $card = $project($item);
            if (! $card) {
                continue;
            }
            $price = $card['availability']['price'] ?? null;
            $weight = null;
            if (isset($price['money']['amount_minor'])) {
                $key = [$price['unit'], $price['kind'], $price['money']['currency'], $price['money']['exponent'], $price['tax_mode']];
                if ($unit && $unit !== $key) {
                    return [[], null];
                }
                $unit = $key;
                $weight = (int) $price['money']['amount_minor'];
            }
            $weights[$ref] = [$weight === null ? 1 : 0, $weight && $descending ? -$weight : (int) $weight, $ref];
            $cards[$ref] = $card;
        }
        asort($weights);

        return [$weights, $unit ? $cards : null];
    }

    public function read(Request $request, string $code, string $kind, array $input, ?string $ref = null): array
    {
        $this->input($kind, $input);
        $market = $this->supply->market($code, 'PC_CATALOG_MARKETS');
        $locale = $request->attributes->get('pc.locale');
        $area = null;
        if (isset($input['area_ref'])) {
            $area = $this->directory->areas($market)->where('ref', $input['area_ref'])->sharedLock()->first();
            Guard::check($area && $this->directory->validArea($market, $area), 403, 'MARKET_DENIED');
        }
        [$items, $facets, $revision] = $this->candidates($market, $locale, $input, $kind === 'detail' ? $ref : null);
        $project = fn ($item) => $this->card($market, $area, $item, $locale, $facets, $kind === 'detail');
        if ($ref !== null) {
            Guard::check(MasterPayload::uuid($ref) && isset($items[$ref]), 404, 'NOT_FOUND');
            $source = $items[$ref];
            $source['path'] = CatalogFields::path($facets['categories'], $source['category_id']);
            $detail = $project($source);
            Guard::check($detail !== null, 404, 'NOT_FOUND');
            if ($kind === 'detail') {
                return $detail + ['catalog_rev' => $revision];
            }
            unset($items[$ref]);
            $items = array_filter($items, fn ($row) => $row['category_id'] === $source['category_id'] || $row['brand_id'] === $source['brand_id']);
        }
        $query = mb_strtolower(trim($input['q'] ?? ''));
        $sort = $input['sort'] ?? 'relevance';
        $brands = $categories = $records = [];
        foreach ($items as $id => $row) {
            $row['path'] = CatalogFields::path($facets['categories'], $row['category_id']);
            $brand = $facets['brands'][$row['brand_id']] ?? null;
            if ((isset($input['brand']) && $input['brand'] !== ($brand['ref'] ?? null))
                || (isset($input['category']) && ! in_array($input['category'], $row['path'], true))) {
                continue;
            }
            $label = mb_strtolower($brand['label'] ?? '');
            $title = mb_strtolower($row['title']);
            if ($query !== '' && ! str_contains($label, $query) && ($kind === 'brands' || ! str_contains($title, $query))) {
                continue;
            }
            if ($kind === 'brands' || $kind === 'categories') {
                if ($kind === 'brands' ? (! $brand || isset($brands[$brand['ref']])) : ! array_diff_key($row['path'], $categories)) {
                    continue;
                }
                if (! $project($row)) {
                    continue;
                }
                if ($brand) {
                    $brands[$brand['ref']] = $brand;
                }
                $categories += array_intersect_key($facets['categories'], $row['path']);

                continue;
            }
            $row['weight'] = [$sort === 'newest' || $query === '' || str_starts_with($title, $query) ? 0 : 1,
                $sort === 'newest' ? 0 : $row['rank'], $row['live'], $id];
            $records[$id] = $row;
        }
        if ($kind === 'categories') {
            return ['roots' => CatalogFields::tree($categories), 'catalog_rev' => $revision];
        }
        $sorts = ['newest', 'relevance'];
        $ready = false;
        if ($kind === 'brands') {
            ksort($brands);
            $records = $brands;
            $ready = true;
        } else {
            uasort($records, static fn ($a, $b) => $a['weight'][0] <=> $b['weight'][0] ?: $a['weight'][1] <=> $b['weight'][1]
                ?: strcmp($b['live'], $a['live']) ?: strcmp($a['ref'], $b['ref']));
        }
        if ($kind === 'products' && $area && isset($input['flow'])
            && in_array($code, explode(',', (string) getenv('PC_CATALOG_PRICE_SORT_MARKETS', true)), true)) {
            [$order, $cards] = $this->priced($records, $project, $sort === 'price_desc');
            if ($cards) {
                array_push($sorts, 'price_asc', 'price_desc');
                if (str_starts_with($sort, 'price_')) {
                    $records = array_replace($order, $cards);
                    $revision = MasterPayload::digest([$revision, $order]);
                } else {
                    $records = $cards;
                }
                $ready = true;
            }
        }
        Guard::check(in_array($sort, $sorts, true), 422, 'SORT_UNAVAILABLE');
        $cursor = new PcCursor($request, 'catalog.'.$kind, $revision);
        $start = $cursor->read($input['cursor'] ?? null);
        Guard::check($start !== null && $start >= 0 && $start <= count($records), 409, 'CURSOR_STALE');
        $limit = (int) ($input['limit'] ?? 24);
        $result = [];
        $next = null;
        $rows = array_values($records);
        for ($i = $start; $i < count($rows); ++$i) {
            $card = $ready ? $rows[$i] : $project($rows[$i]);
            if (! $card) {
                continue;
            }
            if (count($result) === $limit) {
                $next = $cursor->issue($i);
                break;
            }
            $result[] = $card;
        }

        return ['items' => $result, 'next_cursor' => $next, 'catalog_rev' => $revision, 'sorts' => $sorts];
    }
}
