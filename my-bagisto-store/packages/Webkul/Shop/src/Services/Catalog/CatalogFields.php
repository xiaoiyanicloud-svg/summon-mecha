<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 只从当前市场审核过的译稿和真实归类产生公开字段。 */
final class CatalogFields
{
    public static function disclosure(array $line): array
    {
        $extra = $line['technical'] ?? [];
        MasterPayload::valid(is_array($extra) && ! array_diff(array_keys($extra), ['specs', 'compatibility', 'variants', 'media']));
        foreach ($extra as $key => $rows) {
            MasterPayload::valid(is_array($rows) && array_is_list($rows) && count($rows) <= ($key === 'media' ? 12 : 64));
            $seen = [];
            foreach ($rows as $row) {
                if ($key === 'compatibility') {
                    PartnerRules::label($row);
                    continue;
                }
                if ($key === 'media') {
                    MasterPayload::fields($row, ['sha256', 'width', 'height', 'alt', 'type']);
                    MasterPayload::valid(is_string($row['sha256']) && preg_match('/^[a-f0-9]{64}$/D', $row['sha256'])
                        && in_array($row['type'], ['image', 'video'], true));
                    foreach (['width', 'height'] as $field) {
                        MasterPayload::valid(is_int($row[$field]) && $row[$field] > 0 && $row[$field] <= 16384);
                    }
                    PartnerRules::label($row['alt']);
                    continue;
                }
                MasterPayload::fields($row, ['label', $key === 'variants' ? 'variant_ref' : 'value']);
                PartnerRules::label($row['label']);
                if ($key === 'specs') {
                    PartnerRules::label($row['value']);
                } else {
                    MasterPayload::valid(MasterPayload::uuid($row['variant_ref']) && ! isset($seen[$row['variant_ref']]));
                    $seen[$row['variant_ref']] = true;
                }
            }
        }

        return $extra;
    }

    public static function ref(object $market, string $kind, int $id): string
    {
        $hex = hash_hmac('sha256', implode('/', [$market->runtime_region, $market->code, $kind, $id]), config('app.key'));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-8'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    public static function facets(object $market, array $ids, string $locale): array
    {
        $locales = $locale === 'zh' ? ['zh_CN', 'zh'] : [$locale];
        $brands = $categories = [];
        foreach (array_chunk(array_unique(array_column($ids, 'brand_id')), 400) as $part) {
            $rows = DB::table('catalog_brands as b')
                ->leftJoin('attribute_option_translations as tr', fn ($j) => $j->on('tr.attribute_option_id', '=', 'b.attribute_option_id')
                    ->whereIn('tr.locale', $locales))
                ->whereIn('b.id', $part)->where('b.status', 1)->orderBy('tr.locale')
                ->get(['b.id', 'b.name', 'b.name_en', 'tr.label']);
            foreach ($rows as $row) {
                $label = trim((string) match ($locale) {
                    'zh' => $row->name, 'en' => $row->name_en ?: $row->label, default => $row->label,
                });
                if ($label !== '') {
                    $brands[$row->id] = ['ref' => self::ref($market, 'brand', $row->id), 'label' => $label];
                }
            }
        }
        foreach (array_chunk(array_unique(array_column($ids, 'category_id')), 400) as $part) {
            $rows = DB::table('categories as c')->join('category_translations as tr', 'tr.category_id', '=', 'c.id')
                ->whereIn('c.id', $part)->whereIn('tr.locale', $locales)->where('c.status', 1)->orderBy('tr.locale')
                ->get(['c.id', 'c.parent_id', 'tr.name', 'tr.slug']);
            foreach ($rows as $row) {
                if (trim((string) $row->name) !== '') {
                    $categories[$row->id] = ['ref' => self::ref($market, 'category', $row->id),
                        'label' => $row->name, 'slug' => $row->slug, 'parent' => $row->parent_id];
                }
            }
        }

        return compact('brands', 'categories');
    }

    public static function path(array $categories, int $id): array
    {
        $path = [];
        while (isset($categories[$id])) {
            Guard::check(! isset($path[$id]) && count($path) < 32, 409, 'CATALOG_INVALID');
            $path[$id] = $categories[$id]['ref'];
            $id = $categories[$id]['parent'] ?? 0;
        }

        return $path;
    }

    public static function tree(array $categories): array
    {
        $items = [];
        foreach ($categories as $id => $category) {
            $parent = isset($categories[$category['parent']]) ? $category['parent'] : 0;
            unset($category['parent']);
            $items[$parent][$id] = $category;
        }
        $walk = static function (int $id) use (&$walk, $items): array {
            $out = [];
            foreach ($items[$id] ?? [] as $key => $node) {
                $out[] = $node + ['children' => $walk($key)];
            }

            return $out;
        };

        return $walk(0);
    }
}
