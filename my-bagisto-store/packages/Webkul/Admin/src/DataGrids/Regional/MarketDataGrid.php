<?php

declare(strict_types=1);

namespace Webkul\Admin\DataGrids\Regional;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminMarketFeatures;
use Webkul\DataGrid\DataGrid;

/** 区域表格只返回审批过的列，不接收旧 DataGrid 的自由查询、导出或已存筛选 ID。 */
final class MarketDataGrid extends DataGrid
{
    private readonly array $codes;

    public function __construct(private readonly AdminAccess $access, ?string $market = null)
    {
        $region = $access->installation->region;
        $this->codes = array_values(array_filter(array_keys($access->scopes[$region]),
            static fn ($code) => ($market === null || $market === $code)
                && $access->allows($region, $code, 'market.read')));
    }

    public function allowed(): bool
    {
        return (bool) $this->codes;
    }

    public function prepareQueryBuilder(): Builder
    {
        return DB::table('business_markets as m')->leftJoin('market_features as f', 'f.market_id', '=', 'm.id')
            ->whereIn(DB::raw('BINARY m.code'), $this->codes)
            ->select(['m.id as market_id', 'm.seller_org_ref', 'm.ref', 'm.code', 'm.status', 'm.currency', 'm.timezone', 'm.policy_rev',
                'f.area_key', 'f.value', 'f.entry', 'f.flow', 'f.feature', 'f.enabled', 'f.row_version', 'f.effective_at', 'f.expires_at'])
            ->orderBy('m.code')->orderBy('f.id');
    }

    public function prepareColumns(): void
    {
        foreach (['area_key', 'entry', 'flow', 'feature', 'enabled', 'row_version'] as $column) {
            $this->addColumn(['index' => $column, 'label' => trans('admin::regional.'.$column), 'type' => 'string']);
        }
    }

    public function process(): array
    {
        $this->prepareColumns();
        $page = $this->prepareQueryBuilder()->simplePaginate(50, ['*'], 'page', (int) request()->query('page', 1));

        return [
            'items' => AdminMarketFeatures::annotate($this->access, $page->items()),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }
}
