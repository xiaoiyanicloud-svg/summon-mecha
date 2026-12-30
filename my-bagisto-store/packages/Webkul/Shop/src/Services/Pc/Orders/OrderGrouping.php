<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Http\Controllers\API\OrderController;

/** 与手机列表共用商家状态归并和原订单分组。仅对已限定主体及市场的订单批量处理。 */
final class OrderGrouping extends OrderController
{
    public function classify(array $rows): array
    {
        $ids = array_column($rows, 'id');
        $merchant = $this->preloadMerchantSummaries($ids);
        $scene = [];
        foreach (['scene_order_links', 'scene_order_parts'] as $table) {
            foreach (DB::table($table)->whereIn('order_id', $ids)->pluck('order_id') as $id) {
                $scene[$id] = true;
            }
        }
        $groups = [];
        foreach ($rows as $row) {
            $state = $merchant[$row->id]->status ?? null;
            $groups[$row->id] = ['bucket' => isset($scene[$row->id]) ? 'scene'
                : self::resolveListStatusBucket($row->status, (string) $row->order_type, $state), 'fulfillment_state' => $state];
        }

        return $groups;
    }

    public function summarize(Builder $query, string $requested): array
    {
        $counts = $this->emptyStatusCounts();
        $selected = [];
        (clone $query)->select(['id', 'order_type', 'status'])->chunkById(400,
            function ($batch) use (&$counts, &$selected, $requested) {
                foreach ($this->classify($batch->all()) as $id => $state) {
                    $counts['total']++;
                    $counts[$state['bucket']]++;
                    if ($requested === $state['bucket']) {
                        $selected[] = $id;
                    }
                }
            });
        if ($requested !== 'total') {
            $query->whereIntegerInRaw('id', $selected);
        }

        return $counts;
    }
}
