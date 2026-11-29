<?php

namespace Webkul\Admin\Http\Controllers\Catalog;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Category\Models\Category;
use Webkul\Product\Models\Product;
use Webkul\Shop\Models\MerchantProductExt;
use Webkul\Shop\Models\MerchantRentalPlan;
use Webkul\Shop\Services\Catalog\CatalogDetailConfigService;

/**
 * 总后台商品编辑 · RaaS 租售扩展、技术参数、阶梯租期方案与单品详情覆盖维护控制器。
 *
 * 与商家后台共用同一底层数据表（`merchant_product_exts`、`merchant_rental_plans`）：
 * - 对入驻商家商品保留原 `seller_id` / `shop_id` 归属；
 * - 对总后台自营商品自动以 `seller_id = 0, shop_id = 0` 持久化；
 * - 支持单商品维度覆盖详情页保障横幅、服务条款与 FAQ。
 */
class RaasProductController extends Controller
{
    public function __construct(protected CatalogDetailConfigService $detailConfigService) {}

    public function updateProfile(Request $request, int $productId): JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.products.edit')) {
            return response()->json(['message' => '无权修改商品扩展信息。'], 403);
        }

        Product::query()->findOrFail($productId);

        if ($this->isSkillProduct($productId)) {
            return response()->json(['message' => '技能类商品请通过「技能包版本与交付物」面板维护。'], 422);
        }

        $data = $request->validate([
            'product_type'                           => ['required', 'in:'.implode(',', MerchantProductExt::PRODUCT_TYPES)],
            'fulfillment_type'                       => ['required', 'in:sale,rental,both'],
            'price_yuan'                             => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'daily_rent_yuan'                        => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'deposit_yuan'                           => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'min_rent_days'                          => ['required', 'integer', 'min:1', 'max:3650'],
            'sellable_stock'                         => ['required', 'integer', 'min:0', 'max:999999'],
            'rentable_stock'                         => ['required', 'integer', 'min:0', 'max:999999'],
            'safety_stock'                           => ['nullable', 'integer', 'min:0', 'max:999999'],
            'shelf_status'                           => ['nullable', 'in:on_shelf,off_shelf'],
            'compatible_models'                      => ['nullable', 'array', 'max:50'],
            'compatible_models.*'                    => ['string', 'max:64', 'exists:device_model,model_code'],
            'param_specs'                            => ['nullable', 'array', 'max:30'],
            'param_specs.*.name'                     => ['nullable', 'string', 'max:64'],
            'param_specs.*.value'                    => ['nullable', 'string', 'max:200'],
            'detail_override'                        => ['nullable', 'array'],
            'detail_override.banner_mode'            => ['nullable', 'in:inherit,custom,hidden'],
            'detail_override.guarantee_banner_url'   => ['nullable', 'string', 'max:500'],
            'detail_override.guarantee_scope_note'   => ['nullable', 'string', 'max:200'],
            'detail_override.service_title'          => ['nullable', 'string', 'max:80'],
            'detail_override.service_items'          => ['nullable', 'array', 'max:10'],
            'detail_override.service_items.*.label'  => ['nullable', 'string', 'max:24'],
            'detail_override.service_items.*.value'  => ['nullable', 'string', 'max:160'],
            'detail_override.faq_list'               => ['nullable', 'array', 'max:20'],
            'detail_override.faq_list.*.q'           => ['nullable', 'string', 'max:120'],
            'detail_override.faq_list.*.a'           => ['nullable', 'string', 'max:600'],
        ]);

        $paramMap = [];
        foreach (($data['param_specs'] ?? []) as $k => $row) {
            if (is_array($row)) {
                $name = trim((string) ($row['name'] ?? ''));
                $val = trim((string) ($row['value'] ?? ''));
            } else {
                $name = is_string($k) ? trim($k) : '';
                $val = is_scalar($row) ? trim((string) $row) : '';
            }
            if ($name !== '' && $val !== '') {
                $paramMap[mb_substr($name, 0, 64)] = mb_substr($val, 0, 200);
            }
        }

        $compatModels = array_values(array_unique(array_filter(
            array_map(static fn ($c) => trim((string) $c), $data['compatible_models'] ?? [])
        )));

        $priceCents = isset($data['price_yuan']) && $data['price_yuan'] !== ''
            ? (int) round(((float) $data['price_yuan']) * 100)
            : 0;
        $dailyRentCents = isset($data['daily_rent_yuan']) && $data['daily_rent_yuan'] !== ''
            ? (int) round(((float) $data['daily_rent_yuan']) * 100)
            : 0;
        $depositCents = isset($data['deposit_yuan']) && $data['deposit_yuan'] !== ''
            ? (int) round(((float) $data['deposit_yuan']) * 100)
            : 0;

        $savedExt = DB::transaction(function () use ($productId, $data, $paramMap, $compatModels, $priceCents, $dailyRentCents, $depositCents) {
            $ext = MerchantProductExt::query()
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            $targetShelf = (string) ($data['shelf_status'] ?? ($ext->shelf_status ?? MerchantProductExt::SHELF_ON));

            if ($ext) {
                $ext->product_type = (string) $data['product_type'];
                $ext->fulfillment_type = (string) $data['fulfillment_type'];
                $ext->price_cents = max(0, $priceCents);
                $ext->daily_rent_cents = max(0, $dailyRentCents);
                $ext->deposit_cents = max(0, $depositCents);
                $ext->min_rent_days = max(1, (int) $data['min_rent_days']);
                $ext->sellable_stock = max(0, (int) $data['sellable_stock']);
                $ext->rentable_stock = max(0, (int) $data['rentable_stock']);
                $ext->safety_stock = max(0, (int) ($data['safety_stock'] ?? $ext->safety_stock ?? 0));
                $ext->compatible_models = $compatModels;
                $ext->param_specs = $paramMap;
                $ext->shelf_status = $targetShelf;

                if ($targetShelf === MerchantProductExt::SHELF_ON) {
                    if ($ext->review_status !== MerchantProductExt::REVIEW_APPROVED) {
                        $ext->review_status = MerchantProductExt::REVIEW_APPROVED;
                        $ext->reviewed_at = now();
                    }
                    $ext->on_shelf_at = $ext->on_shelf_at ?? now();
                }

                $ext->version = (int) $ext->version + 1;
                $ext->save();

                return $ext;
            }

            return MerchantProductExt::create([
                'product_id'        => $productId,
                'seller_id'         => 0,
                'shop_id'           => 0,
                'product_type'      => (string) $data['product_type'],
                'fulfillment_type'  => (string) $data['fulfillment_type'],
                'compatible_models' => $compatModels,
                'param_specs'       => $paramMap,
                'price_cents'       => max(0, $priceCents),
                'daily_rent_cents'  => max(0, $dailyRentCents),
                'deposit_cents'     => max(0, $depositCents),
                'min_rent_days'     => max(1, (int) $data['min_rent_days']),
                'sellable_stock'    => max(0, (int) $data['sellable_stock']),
                'rentable_stock'    => max(0, (int) $data['rentable_stock']),
                'locked_stock'      => 0,
                'maintenance_stock' => 0,
                'safety_stock'      => max(0, (int) ($data['safety_stock'] ?? 0)),
                'review_status'     => MerchantProductExt::REVIEW_APPROVED,
                'shelf_status'      => $targetShelf,
                'reviewed_at'       => now(),
                'on_shelf_at'       => $targetShelf === MerchantProductExt::SHELF_ON ? now() : null,
                'version'           => 1,
            ]);
        });

        $savedOverride = null;
        if (array_key_exists('detail_override', $request->all())) {
            $savedOverride = $this->detailConfigService->saveProductOverride(
                $productId,
                is_array($data['detail_override'] ?? null) ? $data['detail_override'] : []
            );
        } else {
            $savedOverride = $this->detailConfigService->getProductOverride($productId);
        }

        return response()->json([
            'message' => 'RaaS 租售扩展与单品配置已保存。',
            'data'    => [
                'ext'             => $savedExt,
                'detail_override' => $savedOverride,
            ],
        ]);
    }

    public function storeRentalPlan(Request $request, int $productId): JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.products.edit')) {
            return response()->json(['message' => '无权维护租赁阶梯方案。'], 403);
        }

        $product = Product::query()->findOrFail($productId);

        if ($this->isSkillProduct($productId)) {
            return response()->json(['message' => '技能类商品不支持配置实体租赁阶梯方案。'], 422);
        }

        $data = $request->validate([
            'plan_id'            => ['nullable', 'integer', 'min:1'],
            'name'               => ['required', 'string', 'max:120'],
            'plan_code'          => ['nullable', 'string', 'max:64'],
            'period_unit'        => ['required', 'in:day,week,month,quarter'],
            'min_days'           => ['required', 'integer', 'min:1', 'max:3650'],
            'max_days'           => ['required', 'integer', 'min:1', 'max:3650'],
            'base_price_yuan'    => ['required', 'numeric', 'min:0', 'max:99999999'],
            'deposit_mode'       => ['nullable', 'in:full,ratio,credit_waiver'],
            'deposit_yuan'       => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'overdue_daily_yuan' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'buyout_price_yuan'  => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'enabled'            => ['nullable', 'boolean'],
        ]);

        if ((int) $data['max_days'] < (int) $data['min_days']) {
            return response()->json(['message' => '最长租期天数不能小于最短起租天数。'], 422);
        }

        $basePriceCents = (int) round(((float) $data['base_price_yuan']) * 100);
        $depositCents = isset($data['deposit_yuan']) && $data['deposit_yuan'] !== ''
            ? (int) round(((float) $data['deposit_yuan']) * 100)
            : 0;
        $overdueCents = isset($data['overdue_daily_yuan']) && $data['overdue_daily_yuan'] !== ''
            ? (int) round(((float) $data['overdue_daily_yuan']) * 100)
            : 0;
        $buyoutCents = isset($data['buyout_price_yuan']) && $data['buyout_price_yuan'] !== ''
            ? (int) round(((float) $data['buyout_price_yuan']) * 100)
            : 0;

        $depositRule = [
            'mode'                => (string) ($data['deposit_mode'] ?? 'full'),
            'deposit_cents'       => max(0, $depositCents),
            'overdue_daily_cents' => max(0, $overdueCents),
            'buyout_price_cents'  => max(0, $buyoutCents),
        ];

        $plan = DB::transaction(function () use ($product, $productId, $data, $basePriceCents, $depositRule) {
            $ext = MerchantProductExt::query()->where('product_id', $productId)->first();
            $sellerId = $ext ? (int) $ext->seller_id : 0;
            $shopId = $ext ? (int) $ext->shop_id : 0;

            if (! empty($data['plan_id'])) {
                $existing = MerchantRentalPlan::query()
                    ->where('product_id', $productId)
                    ->where('id', (int) $data['plan_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing->fill([
                    'name'             => trim((string) $data['name']),
                    'plan_code'        => ! empty($data['plan_code']) ? strtoupper(trim((string) $data['plan_code'])) : $existing->plan_code,
                    'period_unit'      => (string) $data['period_unit'],
                    'min_days'         => (int) $data['min_days'],
                    'max_days'         => (int) $data['max_days'],
                    'base_price_cents' => max(0, $basePriceCents),
                    'deposit_rule'     => $depositRule,
                    'enabled'          => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : $existing->enabled,
                    'version'          => (int) $existing->version + 1,
                ]);
                $existing->save();

                return $existing;
            }

            $planCode = ! empty($data['plan_code'])
                ? strtoupper(trim((string) $data['plan_code']))
                : (($product->sku ?: 'PRD'.$productId).'-RP-'.strtoupper(Str::random(4)));

            return MerchantRentalPlan::create([
                'product_id'             => $productId,
                'seller_id'              => $sellerId,
                'shop_id'                => $shopId,
                'plan_code'              => $planCode,
                'name'                   => trim((string) $data['name']),
                'period_unit'            => (string) $data['period_unit'],
                'min_days'               => (int) $data['min_days'],
                'max_days'               => (int) $data['max_days'],
                'base_price_cents'       => max(0, $basePriceCents),
                'price_tiers'            => [],
                'deposit_rule'           => $depositRule,
                'contract_template_code' => 'TPL-ROBOT-RENTAL-STD',
                'enabled'                => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
                'version'                => 1,
            ]);
        });

        return response()->json([
            'message' => '租赁阶梯方案已保存。',
            'data'    => $plan,
        ]);
    }

    public function toggleRentalPlan(Request $request, int $productId, int $planId): JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.products.edit')) {
            return response()->json(['message' => '无权操作租赁阶梯方案。'], 403);
        }

        $plan = MerchantRentalPlan::query()
            ->where('product_id', $productId)
            ->where('id', $planId)
            ->first();

        if (! $plan) {
            return response()->json(['message' => '租赁方案不存在。'], 404);
        }

        $next = $request->has('enabled')
            ? $request->boolean('enabled')
            : ! $plan->enabled;

        $plan->update([
            'enabled' => $next,
            'version' => (int) $plan->version + 1,
        ]);

        return response()->json([
            'message' => $next ? '租赁方案已启用。' : '租赁方案已停用。',
            'data'    => $plan,
        ]);
    }

    public function destroyRentalPlan(int $productId, int $planId): JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.products.edit')) {
            return response()->json(['message' => '无权删除租赁阶梯方案。'], 403);
        }

        $deleted = MerchantRentalPlan::query()
            ->where('product_id', $productId)
            ->where('id', $planId)
            ->delete();

        if (! $deleted) {
            return response()->json(['message' => '租赁方案不存在。'], 404);
        }

        return response()->json(['message' => '租赁方案已删除。']);
    }

    private function isSkillProduct(int $productId): bool
    {
        $skillCategoryId = Category::query()
            ->whereHas('translations', fn ($q) => $q->where('slug', 'skill'))
            ->value('id');

        if (! $skillCategoryId) {
            return false;
        }

        $childIds = Category::query()->where('parent_id', $skillCategoryId)->pluck('id')->all();

        return DB::table('product_categories')
            ->where('product_id', $productId)
            ->whereIn('category_id', [$skillCategoryId, ...$childIds])
            ->exists();
    }
}
