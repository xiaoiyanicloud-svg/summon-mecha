<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Shop\Models\CustomerInvoiceHeader;
use Webkul\Shop\Models\Device;
use Webkul\Shop\Services\Billing\SkillCouponService;
use Webkul\Shop\Services\Merchant\MerchantLineTerms;
use Webkul\Shop\Services\SkillDelivery\SkillMarketService;

/**
 * TOB 统一下单接口（支持只读核价 preview + 事务落单 store）。
 *
 * preview() 与 store() 共用 resolveOrderCalculation() 单一计价内核，确保：
 *   - SKU 价格、租赁方案阶梯价、起租上下限、押金、库存、议价审批、技能优惠码口径 100% 一致；
 *   - preview() 不落库、不锁库存、不强制登录；
 *   - store() 默认强制登录（ORDER_REQUIRE_LOGIN=true），支持买家备注、发票抬头快照、
 *     禁选历史起租日、技能单免收货地址，并返回完整付款引导回执。
 */
class TobOrderController extends APIController
{
    public function __construct(
        protected ProductRepository $productRepository,
        protected OrderRepository $orderRepository,
        protected SkillCouponService $couponService
    ) {}

    /**
     * POST /api/tob-order/preview —— 只读权威核价试算（不落库、不锁库存）。
     */
    public function preview(Request $request): JsonResponse
    {
        $type = (string) $request->input('type', 'rent');
        if ($type === 'custom') {
            return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '定制需求请提交需求单，暂不支持直接核价。', 422);
        }

        try {
            $calc = $this->resolveOrderCalculation($request, false);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        }

        if ($calc instanceof JsonResponse) {
            return $calc;
        }

        $wechatPayEnabled = config('payment_gateways.gateways.wechat.production_safe') === true;
        $corporatePayEnabled = (bool) config('payment_gateways.corporate.enabled', true);
        $paymentMode = $wechatPayEnabled ? 'online'
            : (! config('payment_gateways.gateways.'.config('payment_gateways.default', 'mock').'.production_safe', false) ? 'offline' : 'online');

        return response()->json([
            'success' => true,
            'data'    => [
                'order_type'            => $calc['order_type'],
                'lines'                 => $calc['preview_lines'],
                'total_qty'             => $calc['total_qty'],
                'rent_days'             => $calc['default_rent_days'],
                'start_date'            => $calc['start_date'] !== '' ? $calc['start_date'] : null,
                'end_date'              => $calc['end_date'] !== '' ? $calc['end_date'] : null,
                'sub_total'             => round((float) $calc['total'], 2),
                'discount_amount'       => round((float) $calc['discount'], 2),
                'grand_total'           => round(max(0, (float) $calc['total'] - (float) $calc['discount']), 2),
                'deposit_yuan'          => $calc['total_deposit_cents'] > 0 ? number_format($calc['total_deposit_cents'] / 100, 2, '.', '') : null,
                'coupon_code'           => $calc['coupon_code'] !== '' ? $calc['coupon_code'] : null,
                'coupon_valid'          => $calc['coupon_valid'],
                'coupon_message'        => $calc['coupon_message'],
                'payment_mode'          => $paymentMode,
                'wechat_pay_enabled'    => $wechatPayEnabled,
                'corporate_pay_enabled' => $corporatePayEnabled,
            ],
        ]);
    }

    /**
     * POST /api/tob-order —— 创建 TOB 订单。
     */
    public function store(Request $request): JsonResponse
    {
        $type = (string) $request->input('type', 'rent');
        if ($type === 'skill' && ! config('skill_delivery.checkout_enabled', true)) {
            return $this->fail(ApiErrorCode::SKILL_ORDER_TYPE_MISMATCH, '技能当前仅开放定制与预约部署，请前往提交定制需求。', 409);
        }
        $all = $request->all();
        $itemsInput = $all['items'] ?? $request->input('items');
        $hasItems = is_array($itemsInput) && ! empty($itemsInput);

        if (in_array($type, ['custom', 'plan'], true)) {
            $candidateIds = array_values(array_unique(array_filter(array_merge(
                [(int) $request->input('product_id', 0)],
                $hasItems ? array_map(fn ($it) => is_array($it) ? (int) ($it['product_id'] ?? 0) : 0, $itemsInput) : []
            ))));
            foreach ($candidateIds as $checkId) {
                if (app(SkillMarketService::class)->isSkill($checkId)) {
                    return $this->fail(ApiErrorCode::SKILL_ORDER_TYPE_MISMATCH, '技能商品请通过技能详情页购买。', 409);
                }
            }
        }

        // 旧 custom 只适配成独立需求，永不创建零元订单；旧客户端必须展示需求回执。
        if ($request->input('type') === 'custom') {
            return app(SceneWorkflowController::class)->store($this->adaptLegacyCustom($request), app(\Webkul\Shop\Services\Scenes\SceneRequestService::class));
        }

        // SC3 报价履约专用元数据只能由 SceneOrderConversionService 写入，严禁客户端直接伪造透传。
        $hasQuoteToken = $request->filled('scene_quote_id')
            || $request->filled('additional.scene')
            || collect(is_array($itemsInput) ? $itemsInput : [])->contains(
                fn ($line) => is_array($line) && (! empty($line['scene_quote_id']) || ! empty($line['additional']['scene']))
            );
        $isEmptyPlanRequest = $request->input('type') === 'plan' && ! $request->filled('product_id') && ! $hasItems;
        if ($hasQuoteToken || $isEmptyPlanRequest) {
            return response()->json(['code' => 'SCENE_QUOTE_REQUIRED', 'message' => '场景定制及正式报价履约请先提交需求并确认正式报价。'], 409);
        }

        if (! $request->filled('submission_key') && $request->hasHeader('Idempotency-Key')) {
            $request->merge(['submission_key' => $request->header('Idempotency-Key')]);
        }
        $request->validate(['submission_key' => 'nullable|string|regex:/^[A-Za-z0-9._:-]{12,100}$/']);
        try {
            return DB::transaction(function () use ($request) {
                if (! $request->filled('submission_key')) {
                    return $this->storeWithinTransaction($request, legacySingleAddress: true);
                }
                $customer = auth()->guard('customer')->user();
                if (! $customer && config('payment_gateways.require_login_for_order', true)) {
                    return $this->fail(ApiErrorCode::UNAUTHENTICATED, '下单请先登录。', 401);
                }
                $owner = $customer ? 'customer:'.$customer->id : 'guest:'.$this->guestKey($request);
                if ($owner === 'guest:') {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '请先取得游客标识。', 422);
                }
                $key = hash('sha256', $owner.'|'.$request->input('submission_key'));
                $digest = \Webkul\Shop\Services\Scenes\SceneWorkflow::hash($request->all());
                DB::table('order_submissions')->insertOrIgnore([
                    'submission' => $key, 'payload_hash' => $digest, 'created_at' => now(),
                ]);
                $row = DB::table('order_submissions')->where('submission', $key)->lockForUpdate()->firstOrFail();
                if ($digest !== $row->payload_hash) {
                    return $this->fail(ApiErrorCode::CONFLICT, '该提交号对应另一份订单，请核对原单后重新确认。', 409);
                }
                if ($row->receipt !== null) {
                    return response()->json(json_decode($row->receipt, true, 512, JSON_THROW_ON_ERROR));
                }
                $response = $this->storeWithinTransaction($request, legacySingleAddress: true);
                $saved = DB::table('order_submissions')->where('submission', $key);
                if ($response->isSuccessful()) {
                    $saved->update(['receipt' => $response->getContent()]);
                } else {
                    $saved->delete();
                }

                return $response;
            }, 3);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $errorId = (string) Str::uuid();
            \Illuminate\Support\Facades\Log::error('TOB_ORDER_FAILED', [
                'error_id'  => $errorId,
                'exception' => get_class($e),
                'at'        => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return $this->fail(ApiErrorCode::ORDER_CREATE_FAILED, '订单未能创建，请稍后重试', 500, ['error_id' => $errorId]);
        }
    }

    private function adaptLegacyCustom(Request $request): Request
    {
        $request->merge([
            'original_text' => $request->input('demand') ?: $request->input('product_name', '定制咨询'),
            'contact'       => [
                'name'    => $request->input('name'),
                'phone'   => $request->input('phone'),
                'company' => $request->input('company'),
                'wechat'  => $request->input('wechat'),
            ],
            'facts'  => $request->input('facts', []),
            'source' => 'legacy_custom',
        ]);

        return $request;
    }

    /**
     * preview() 与 storeWithinTransaction() 共用的唯一计价与校验内核。
     *
     * @return array<string, mixed>|JsonResponse
     */
    protected function resolveOrderCalculation(Request $request, bool $forWrite): array|JsonResponse
    {
        $type = (string) $request->input('type', 'rent');
        $isCustom = $type === 'custom';
        $isSkill = $type === 'skill';
        $isRentalFlow = in_array($type, ['rent', 'plan'], true);

        $all = $request->all();
        $itemsInput = $all['items'] ?? $request->input('items');
        $isMulti = is_array($itemsInput) && ! empty($itemsInput);

        $rules = [
            'product_id'             => (($isCustom || $isMulti) ? 'nullable' : 'required').'|integer|exists:products,id',
            'qty'                    => ($isMulti ? 'nullable' : 'required').'|integer|min:1|max:999',
            'type'                   => 'required|in:rent,buy,plan,custom,skill,accessory',
            'items'                  => $isMulti ? 'required|array|min:1|max:50' : 'nullable',
            'items.*.product_id'     => ($isMulti ? 'required' : 'nullable').'|integer|exists:products,id',
            'items.*.qty'            => ($isMulti ? 'required' : 'nullable').'|integer|min:1|max:999',
            'items.*.price'          => 'nullable|numeric|min:0|max:10000000',
            'items.*.rent_days'      => 'nullable|integer|min:1|max:3650',
            'scene_id'               => 'nullable|integer|min:1|max:4294967295',
            'scene_revision_id'      => 'nullable|integer|min:1|max:4294967295',
            'from'                   => 'nullable|in:scene,custom_plan',
            'product_name'           => 'nullable|string',
            'sku'                    => 'nullable|string',
            'approval_ref'           => 'nullable|string|max:80',
            'sku_id'                 => 'nullable|integer|min:1',
            'rental_plan_id'         => 'nullable|integer|min:1',
            'items.*.sku_id'         => 'nullable|integer|min:1',
            'items.*.rental_plan_id' => 'nullable|integer|min:1',
            'price'                  => 'nullable|numeric|min:0|max:10000000',
            'rent_days'              => 'nullable|integer|min:1|max:3650',
            'startDate'              => 'nullable|string|max:20',
            'endDate'                => 'nullable|string|max:20',
            'coupon_code'            => 'nullable|string|max:64',
            'buyer_remark'           => 'nullable|string|max:500',
            'invoice_header_id'      => 'nullable|integer|min:1',
        ];

        if ($forWrite) {
            $rules['name'] = 'required|string|max:255';
            $rules['phone'] = 'required|string';
            $rules['city'] = ($isCustom || $isSkill ? 'nullable' : 'required').'|string';
            $rules['address'] = ($isCustom || $isSkill ? 'nullable' : 'required').'|string';
        }

        $request->validate($rules);

        $customer = auth()->guard('customer')->user();

        if ($forWrite) {
            if ($type === 'skill' && ! $customer) {
                return $this->fail(ApiErrorCode::SKILL_LOGIN_REQUIRED, '购买技能需要先登录。', 401);
            }
            if (! $customer && config('payment_gateways.require_login_for_order', true)) {
                return $this->fail(ApiErrorCode::UNAUTHENTICATED, '下单请先登录。', 401);
            }
        }

        $startDate = trim((string) $request->input('startDate', ''));
        $endDate = trim((string) $request->input('endDate', ''));
        $parsedStart = null;
        $parsedEnd = null;
        if ($isRentalFlow && $startDate !== '') {
            try {
                $parsedStart = Carbon::createFromFormat('!Y-m-d', $startDate);
            } catch (\Throwable) {
                $parsedStart = null;
            }
            if (! $parsedStart || $parsedStart->format('Y-m-d') !== $startDate) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '起租日期格式无效，请重新选择日期。', 422);
            }
            if ($parsedStart->lt(Carbon::today())) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '起租日期不能早于今日，请重新选择。', 422);
            }
            if ($endDate !== '') {
                try {
                    $parsedEnd = Carbon::createFromFormat('!Y-m-d', $endDate);
                } catch (\Throwable) {
                    $parsedEnd = null;
                }
                if (! $parsedEnd || $parsedEnd->format('Y-m-d') !== $endDate) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '结束日期格式无效，请重新选择日期。', 422);
                }
                if ($parsedEnd->lt($parsedStart)) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '结束日期不能早于起租日期。', 422);
                }
            }
        }

        $invoicePreference = null;
        if ($forWrite && $request->filled('invoice_header_id')) {
            if (! $customer || ! Schema::hasTable('customer_invoice_headers')) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '请先登录后再选择发票抬头。', 422);
            }
            $header = CustomerInvoiceHeader::query()
                ->where('id', (int) $request->input('invoice_header_id'))
                ->where('customer_id', $customer->id)
                ->first();
            if (! $header) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '所选发票抬头不存在或不属于当前账号。', 422);
            }
            $invoicePreference = [
                'id'              => (int) $header->id,
                'type'            => (string) $header->type,
                'invoice_kind'    => (string) ($header->invoice_kind ?? 'ordinary'),
                'title'           => (string) $header->title,
                'tax_no'          => $header->tax_no ?: null,
                'receive_email'   => $header->receive_email ?: null,
                'bank_name'       => $header->bank_name ?: null,
                'bank_account'    => $header->bank_account ?: null,
                'company_address' => $header->company_address ?: null,
                'company_phone'   => $header->company_phone ?: null,
            ];
        }

        $channel = core()->getCurrentChannel();
        $baseCurrency = core()->getBaseCurrencyCode();

        $deviceId = null;
        if ($type === 'skill' && $customer) {
            $requestedDeviceId = (int) $request->input('device_id', 0);
            if ($requestedDeviceId) {
                $deviceId = Device::query()
                    ->where('customer_id', $customer->id)
                    ->where('id', $requestedDeviceId)
                    ->where('bind_status', Device::STATUS_BOUND)
                    ->value('id');
            }
        }

        $rentPeriod = (string) $request->input('rentPeriod', '');
        $sceneName = (string) $request->input('scene', '');
        $defaultRentDays = $isRentalFlow
            ? max(1, (int) ($request->input('rent_days') ?: (($isMulti && isset($itemsInput[0]['rent_days'])) ? $itemsInput[0]['rent_days'] : 1)))
            : 1;

        if ($isMulti) {
            $mergedByProduct = [];
            foreach ($itemsInput as $it) {
                $pid = (int) ($it['product_id'] ?? 0);
                $lineQty = max(1, (int) ($it['qty'] ?? 1));
                $lineDays = $isRentalFlow ? max(1, (int) ($it['rent_days'] ?? $defaultRentDays)) : 1;
                if ($isRentalFlow && $lineDays !== $defaultRentDays) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '多机合单须使用同一租期天数。', 422);
                }
                if (! isset($mergedByProduct[$pid])) {
                    $mergedByProduct[$pid] = [
                        'product_id'     => $pid,
                        'sku_id'         => $it['sku_id'] ?? null,
                        'rental_plan_id' => $it['rental_plan_id'] ?? null,
                        'qty'            => $lineQty,
                        'price'          => (float) ($it['price'] ?? 0),
                        'rent_days'      => $lineDays,
                    ];
                } else {
                    if ($mergedByProduct[$pid]['sku_id'] != ($it['sku_id'] ?? null)
                        || $mergedByProduct[$pid]['rental_plan_id'] != ($it['rental_plan_id'] ?? null)) {
                        return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '同一商品不同规格或方案请分单。', 422);
                    }
                    $mergedByProduct[$pid]['qty'] += $lineQty;
                    if ($mergedByProduct[$pid]['qty'] > 999) {
                        return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '单款设备合并数量不能超过 999 台。', 422);
                    }
                }
            }
            $lines = array_values($mergedByProduct);
        } else {
            $lines = [[
                'product_id'     => (int) $request->input('product_id'),
                'sku_id'         => $request->input('sku_id'),
                'rental_plan_id' => $request->input('rental_plan_id'),
                'qty'            => max(1, (int) $request->input('qty', 1)),
                'price'          => (float) $request->input('price', 0),
                'rent_days'      => $defaultRentDays,
            ]];
        }

        if ($isRentalFlow && $parsedStart && $parsedEnd) {
            $expectedEnd = $parsedStart->copy()->addDays($defaultRentDays)->format('Y-m-d');
            if ($endDate !== $expectedEnd) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '结束日期与租期天数不匹配，请重新确认租期。', 422);
            }
        }

        if ($problem = app(SkillMarketService::class)->purchaseProblem(array_column($lines, 'product_id'), $customer?->id, $type)) {
            return $this->fail($problem['code'], $problem['message'], $problem['status']);
        }

        $productIds = array_values(array_filter(array_column($lines, 'product_id')));
        if ($productIds !== []
            && Schema::hasTable('scene_sku_mappings')
            && DB::table('scene_sku_mappings')->where('mode', 'service')->whereNotNull('approved_by')->whereIn('product_id', $productIds)->exists()) {
            return response()->json(['code' => 'SCENE_QUOTE_REQUIRED', 'message' => '场景定制服务 SKU 必须通过正式报价单确认。'], 409);
        }

        $accessoryCategoryId = null;
        if ($type === 'accessory') {
            $accessoryCategoryId = \Webkul\Category\Models\Category::query()
                ->whereHas('translations', fn ($q) => $q->where('slug', 'accessory'))
                ->value('id');
            if (! $accessoryCategoryId) {
                return $this->fail(ApiErrorCode::ACCESSORY_UNAVAILABLE, '配件目录暂不可用，请稍后再试。', 503);
            }
        }

        $typeLabels = ['rent' => '租赁', 'buy' => '购买', 'plan' => '方案', 'custom' => '定制', 'skill' => '技能', 'accessory' => '配件'];

        if ($isCustom && ! $isMulti && empty($lines[0]['product_id'])) {
            $anchor = $this->productRepository->findByField('sku', 'LEAD-CUSTOM')->first();
            if (! $anchor) {
                return $this->fail(ApiErrorCode::LEAD_ANCHOR_MISSING, '缺少线索锚点商品:请在后台创建 sku 为 LEAD-CUSTOM 的商品', 422);
            }
            $lines[0]['product_id'] = $anchor->id;
        }

        $sceneContext = app(\Webkul\Shop\Services\Scenes\SceneOrderGuard::class)->check(
            $request->only(['type', 'from', 'scene_id', 'scene_revision_id']), array_column($lines, 'product_id'), (int) $channel->id
        );
        if (isset($sceneContext['code'])) {
            return $this->fail($sceneContext['code'], $sceneContext['message'], 422);
        }
        if ($sceneContext) {
            $sceneName = $sceneContext['scene_name'];
        }

        $approval = null;
        if ($request->filled('approval_ref') && (! $customer || $isMulti || $sceneContext
            || ! in_array($type, ['rent', 'buy'], true) || $request->filled('rental_plan_id'))) {
            return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '议价仅限登录客户的普通单品订单，不叠加租赁方案。', 409);
        }

        $orderItems = [];
        $previewLines = [];
        $pendingMerchantLocks = [];
        $total = 0.0;
        $totalQty = 0;
        $totalDepositCents = 0;

        $hasExtTable = Schema::hasTable('merchant_product_exts');
        $hasPlanTable = Schema::hasTable('merchant_rental_plans');
        $hasInvTable = Schema::hasTable('product_inventories');
        $invHasChannelId = $hasInvTable && Schema::hasColumn('product_inventories', 'channel_id');
        $channelInvSourceIds = ($hasInvTable && ! $invHasChannelId && Schema::hasTable('channel_inventory_sources'))
            ? DB::table('channel_inventory_sources')
                ->where('channel_id', (int) $channel->id)
                ->pluck('inventory_source_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];
        $extHasSeller = $hasExtTable && Schema::hasColumn('merchant_product_exts', 'seller_id');
        $extHasShelf = $hasExtTable && Schema::hasColumn('merchant_product_exts', 'shelf_status');

        foreach ($lines as $line) {
            $product = $this->productRepository->with('parent')->find($line['product_id']);
            if (! $product) {
                return $this->fail(ApiErrorCode::PRODUCT_NOT_FOUND, '商品不存在(ID: '.$line['product_id'].')', 422);
            }
            if (! $isCustom && isset($product->status) && (int) $product->status === 0) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」已下架，暂不可下单。", 422);
            }
            if ($type === 'accessory') {
                $isSellableAccessory = (int) $product->status === 1
                    && $product->categories()->where('categories.id', $accessoryCategoryId)->exists();
                if (! $isSellableAccessory) {
                    return $this->fail(ApiErrorCode::ACCESSORY_ORDER_TYPE_MISMATCH, '该商品不是可售配件，不能按配件下单。', 422);
                }
            }

            $availableStock = null;
            if (! $isCustom && $type !== 'skill' && ! empty($product->manage_stock) && $hasInvTable) {
                $invQuery = DB::table('product_inventories')->where('product_id', $product->id);
                if ($invHasChannelId) {
                    $invQuery->where(fn ($q) => $q->whereNull('channel_id')->orWhere('channel_id', (int) $channel->id));
                } elseif ($channelInvSourceIds !== []) {
                    $invQuery->whereIn('inventory_source_id', $channelInvSourceIds);
                }
                if ($forWrite) {
                    $invQuery->lockForUpdate();
                }
                $availInv = (int) $invQuery->get(['qty'])->sum('qty');
                // 只在获准共售的正式下单中核对渠道预占。原预览与未启用渠道仍沿用原数量。
                if ($forWrite && getenv('PC_SHARED_INVENTORY', true)) {
                    $availInv = \Webkul\Shop\Services\Pc\Orders\SharedInventory::available((int) $channel->id, (int) $product->id, $availInv);
                }
                $availableStock = $availInv;
                if ($availInv < $line['qty']) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」库存不足（当前可用 {$availInv} 台）。", 422);
                }
            }

            $days = $isRentalFlow ? $line['rent_days'] : 1;
            $unitDepositYuan = null;
            $lineDepositYuan = null;
            $lineDepositCents = 0;
            $extDailyRentYuan = 0.0;
            $extPriceYuan = 0.0;
            $minRentDays = 1;
            $maxRentDays = null;
            $terms = null;
            $extRow = null;

            if ($hasExtTable && ! $isCustom && $type !== 'skill') {
                $extQuery = DB::table('merchant_product_exts')->where('product_id', $product->id);
                if ($forWrite) {
                    $extQuery->lockForUpdate();
                }
                $extRow = $extQuery->first();
                if ($extRow) {
                    if ($extHasSeller && $extHasShelf && ! empty($extRow->seller_id) && ($extRow->shelf_status ?? null) === 'off_shelf') {
                        return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」已下架，暂不可下单。", 422);
                    }
                    if ((int) ($extRow->daily_rent_cents ?? 0) > 0) {
                        $extDailyRentYuan = ((int) $extRow->daily_rent_cents) / 100;
                    }
                    if (property_exists($extRow, 'price_cents') && (int) ($extRow->price_cents ?? 0) > 0) {
                        $extPriceYuan = ((int) $extRow->price_cents) / 100;
                    }
                    if ($extHasSeller && ! empty($extRow->seller_id) && ! empty($extRow->shop_id)) {
                        $terms = MerchantLineTerms::resolve($extRow, $isRentalFlow, $days, $line['qty'], $line);
                        $extPriceYuan = $extDailyRentYuan = $terms['unit'] / 100;
                    }
                    if ($isRentalFlow) {
                        $extMin = (int) ($extRow->min_rent_days ?? 1);
                        if ($extMin > $minRentDays) {
                            $minRentDays = $extMin;
                        }
                        $unitDepCents = max(0, (int) ($terms['deposit'] ?? $extRow->deposit_cents ?? 0));
                        if ($unitDepCents > 0) {
                            $lineDepositCents = $unitDepCents * $line['qty'];
                            $unitDepositYuan = number_format($unitDepCents / 100, 2, '.', '');
                            $lineDepositYuan = number_format($lineDepositCents / 100, 2, '.', '');
                        }
                        $ft = (string) ($extRow->fulfillment_type ?? '');
                        if (property_exists($extRow, 'rentable_stock') && (in_array($ft, ['rent', 'rental', 'both'], true) || ($extHasSeller && ! empty($extRow->seller_id)))) {
                            $rentStock = (int) ($extRow->rentable_stock ?? 0);
                            $availableStock = $availableStock === null ? $rentStock : min($availableStock, $rentStock);
                            if ($terms && $terms['sku']) {
                                $availableStock = min($availableStock, (int) $terms['sku']->rentable_stock);
                            }
                            if ($rentStock < $line['qty']) {
                                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」当前可租库存不足（剩余 {$rentStock} 台）。", 422);
                            }
                        }
                    } elseif (in_array($type, ['buy', 'accessory'], true) && $extHasSeller && ! empty($extRow->seller_id)) {
                        $ft = (string) ($extRow->fulfillment_type ?? '');
                        if (in_array($ft, ['sale', 'both'], true) && property_exists($extRow, 'sellable_stock')) {
                            $sellStock = (int) ($extRow->sellable_stock ?? 0);
                            $availableStock = $availableStock === null ? $sellStock : min($availableStock, $sellStock);
                            if ($terms && $terms['sku']) {
                                $availableStock = min($availableStock, (int) $terms['sku']->sellable_stock);
                            }
                            if ($sellStock < $line['qty']) {
                                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」当前可售库存不足（剩余 {$sellStock} 件）。", 422);
                            }
                        }
                    }
                }
            }

            if ($isRentalFlow) {
                if ($hasPlanTable) {
                    $enabledPlans = DB::table('merchant_rental_plans')
                        ->where('product_id', $product->id)
                        ->where('enabled', 1)
                        ->get(['min_days', 'max_days']);
                    if ($enabledPlans->isNotEmpty()) {
                        $planMin = (int) $enabledPlans->min('min_days');
                        if ($planMin > $minRentDays) {
                            $minRentDays = $planMin;
                        }
                        $planMax = (int) $enabledPlans->max('max_days');
                        if ($planMax > 0) {
                            $maxRentDays = max($minRentDays, $planMax);
                        }
                    }
                }
                if ($minRentDays > 1 && $days < $minRentDays) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」最低起租 {$minRentDays} 天（当前选择了 {$days} 天）。", 422);
                }
                if ($maxRentDays !== null && $days > $maxRentDays) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "「{$product->name}」单次最长可租 {$maxRentDays} 天（当前选择了 {$days} 天）。", 422);
                }
            }

            $catalogPrice = (float) ($product->getTypeInstance()->getMinimalPrice() ?: $product->price);
            $merchantPrice = $isRentalFlow ? $extDailyRentYuan : $extPriceYuan;
            $ordinary = in_array($type, ['rent', 'buy'], true) && empty($sceneContext);
            $unitPrice = round(($terms && $merchantPrice > 0) ? $merchantPrice : ($catalogPrice ?: $merchantPrice), 2);
            $approvalApplied = false;

            if ($request->filled('approval_ref')) {
                $appQuery = DB::table('merchant_price_approvals')->where([
                    'customer_id' => $customer->id, 'product_id' => $product->id,
                    'sku_id' => $terms['sku']->id ?? 0, 'mode' => $type, 'qty' => $line['qty'], 'days' => $days,
                ])->latest('id');
                if ($forWrite) {
                    $appQuery->lockForUpdate();
                }
                $approval = $appQuery->first();
                if (! $approval || $approval->approval_ref !== $request->input('approval_ref')
                    || $approval->order_id || now()->gte($approval->expires_at)) {
                    return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, "议价未匹配、过期或已使用。当前标准单价 ¥{$unitPrice}，请重新确认。", 409);
                }
                $unitPrice = $approval->unit_cents / 100;
                $approvalApplied = true;
            }

            $freeSkill = $type === 'skill' && $unitPrice === 0.0 && is_numeric($product->price)
                && (float) $product->price === 0.0 && ! $approval;
            if (! $isCustom && $unitPrice <= 0 && ! $freeSkill) {
                return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '商品尚未配置有效价格，请联系商家。', 409);
            }

            if ($forWrite && $ordinary && ($line['price'] > 0 || $approval || $request->boolean('confirm_price')) && round($line['price'] * 100) !== round($unitPrice * 100)) {
                return response()->json([
                    'code' => 'PRICE_CHANGED', 'product_id' => $product->id, 'unit_price' => $unitPrice,
                    'message' => "「{$product->name}」最新单价为 ¥{$unitPrice}，请重新确认数量和金额。",
                ], 409);
            }

            $pName = $product->name;
            if ($isCustom) {
                $unitPrice = 0;
                $pName = (string) $request->input('product_name', '定制咨询');
            }

            $linePrice = $isRentalFlow ? $unitPrice * $days : $unitPrice;
            $lineTotal = $linePrice * $line['qty'];
            $lineEndDate = ($isRentalFlow && $parsedStart)
                ? $parsedStart->copy()->addDays($days)->format('Y-m-d')
                : '';

            $badgeLabel = ($isRentalFlow && ! empty($sceneContext)) ? '租赁' : ($typeLabels[$type] ?? '购买');
            $itemName = ($sceneName !== '' ? $sceneName.' · ' : '').$pName.'【'.$badgeLabel.'】';
            if ($isRentalFlow) {
                $itemName .= $rentPeriod !== '' ? '（租期'.$rentPeriod.'）' : '（'.$days.'天）';
                if ($startDate !== '' && $lineEndDate !== '') {
                    $itemName .= '（'.$startDate.'~'.$lineEndDate.'）';
                }
            }
            if ($isCustom) {
                $extra = collect([
                    $request->input('company') ? '公司：'.$request->input('company') : '',
                    $request->input('wechat') ? '微信：'.$request->input('wechat') : '',
                    $request->input('demand') ? '需求：'.mb_substr((string) $request->input('demand'), 0, 80) : '',
                ])->filter()->implode('｜');
                if ($extra !== '') {
                    $itemName .= '（'.mb_substr($extra, 0, 160).'）';
                }
            }

            $additional = null;
            if ($sceneContext) {
                $additional = [
                    'scene_rental' => [
                        'source'            => $sceneContext['source'],
                        'scene_id'          => $sceneContext['scene_id'],
                        'scene_name'        => $sceneContext['scene_name'],
                        'scene_revision_id' => $sceneContext['scene_revision_id'] ?? null,
                        'rent_days'         => $days,
                        'start_date'        => $startDate !== '' ? $startDate : null,
                        'end_date'          => $lineEndDate !== '' ? $lineEndDate : null,
                        'daily_price'       => $unitPrice,
                        'qty'               => $line['qty'],
                        'min_rent_days'     => $minRentDays,
                        'max_rent_days'     => $maxRentDays,
                        'unit_deposit_yuan' => $unitDepositYuan,
                        'deposit_yuan'      => $lineDepositYuan,
                    ],
                ];
            } elseif ($isRentalFlow) {
                $additional = [
                    'rental' => [
                        'rent_days'         => $days,
                        'rent_period'       => $rentPeriod !== '' ? $rentPeriod : ($days.'天'),
                        'start_date'        => $startDate !== '' ? $startDate : null,
                        'end_date'          => $lineEndDate !== '' ? $lineEndDate : null,
                        'daily_price'       => $unitPrice,
                        'qty'               => $line['qty'],
                        'min_rent_days'     => $minRentDays,
                        'max_rent_days'     => $maxRentDays,
                        'unit_deposit_yuan' => $unitDepositYuan,
                        'deposit_yuan'      => $lineDepositYuan,
                    ],
                ];
            }
            if ($type === 'skill') {
                $additional = [
                    'skill' => [
                        'device_id'  => $deviceId,
                        'ordered_at' => now()->toDateTimeString(),
                    ],
                ];
            }

            $skuName = $terms ? ($terms['sku']?->name ?? null) : null;
            $planName = $terms ? ($terms['plan']?->name ?? null) : null;
            if ($terms) {
                $additional['merchant_terms'] = [
                    'sku_id'           => $terms['sku']?->id ?? null,
                    'sku_name'         => $skuName,
                    'plan_id'          => $terms['plan_id'] ?? null,
                    'plan_name'        => $planName,
                    'approval_version' => $approval?->id,
                    'unit_cents'       => (int) round($unitPrice * 100),
                ];
            }

            if ($extRow && $extHasSeller && ! empty($extRow->seller_id) && ! empty($extRow->shop_id)) {
                $pendingMerchantLocks[] = [
                    'ext'              => $extRow,
                    'terms'            => $terms,
                    'product_id'       => (int) $product->id,
                    'product_name'     => (string) ($pName ?: ('商品 #'.$product->id)),
                    'sku_code'         => $terms['sku']?->sku_code ?? (string) ($product->sku ?: ('SKU-'.$product->id)),
                    'fulfillment_type' => $isRentalFlow ? 'rental' : 'sale',
                    'qty'              => $line['qty'],
                    'days'             => $days,
                    'start_date'       => $startDate,
                    'end_date'         => $lineEndDate,
                    'unit_price_cents' => (int) round($unitPrice * 100),
                    'subtotal_cents'   => (int) round($lineTotal * 100),
                    'deposit_cents'    => $lineDepositCents,
                ];
            }

            $orderItems[] = [
                'product_id'   => $product->id,
                'product_type' => get_class($product),
                'type'         => $product->type,
                'sku'          => $product->sku,
                'name'         => $itemName,
                'qty_ordered'  => $line['qty'],
                'price'        => $linePrice,
                'base_price'   => $linePrice,
                'total'        => $lineTotal,
                'base_total'   => $lineTotal,
                'additional'   => $additional,
            ];

            $previewLines[] = [
                'product_id'       => (int) $product->id,
                'name'             => (string) $pName,
                'sku_id'           => $terms ? ($terms['sku']?->id ?? null) : null,
                'sku_name'         => $skuName,
                'plan_id'          => $terms ? ($terms['plan_id'] ?? null) : null,
                'plan_name'        => $planName,
                'qty'              => $line['qty'],
                'rent_days'        => $days,
                'unit_price'       => round($unitPrice, 2),
                'line_total'       => round($lineTotal, 2),
                'min_rent_days'    => $minRentDays,
                'max_rent_days'    => $maxRentDays,
                'available_stock'  => $availableStock,
                'deposit_yuan'     => $lineDepositYuan,
                'approval_applied' => $approvalApplied,
            ];

            $total += $lineTotal;
            $totalQty += $line['qty'];
            $totalDepositCents += $lineDepositCents;
        }

        // B-18 技能单优惠码核验
        $couponCode = trim((string) $request->input('coupon_code', ''));
        $discount = 0.0;
        $appliedRuleId = null;
        $couponValid = null;
        $couponMessage = '';

        if ($couponCode !== '') {
            if ($type !== 'skill') {
                if ($forWrite) {
                    return $this->fail(ApiErrorCode::COUPON_INVALID, '优惠码仅适用于技能订单。', 422);
                }
                $couponValid = false;
                $couponMessage = '优惠码仅适用于技能订单。';
            } else {
                $couponResult = $this->couponService->resolve(
                    $couponCode,
                    $customer?->id,
                    $customer?->customer_group_id ? (int) $customer->customer_group_id : null,
                    (int) $channel->id,
                    (float) $total,
                    (int) $totalQty,
                );

                if (! $couponResult['ok']) {
                    if ($forWrite) {
                        return $this->fail(ApiErrorCode::COUPON_INVALID, (string) $couponResult['message'], 422);
                    }
                    $couponValid = false;
                    $couponMessage = (string) $couponResult['message'];
                } else {
                    $couponValid = true;
                    $couponMessage = '优惠码可用';
                    $discount = (float) $couponResult['discount'];
                    $appliedRuleId = (int) $couponResult['rule']->id;

                    if ($total > 0) {
                        $allocated = $running = 0;
                        foreach ($orderItems as &$oi) {
                            $running += (int) round($oi['total'] * 100);
                            $share = (int) round(round($discount * 100) * $running / round($total * 100));
                            $oi['discount_amount'] = ($share - $allocated) / 100;
                            $allocated = $share;
                            $oi['base_discount_amount'] = $oi['discount_amount'];
                        }
                        unset($oi);
                    }
                }
            }
        }

        $buyerRemark = trim((string) $request->input('buyer_remark', ''));
        if (! empty($orderItems)) {
            $firstAdditional = is_array($orderItems[0]['additional'] ?? null) ? $orderItems[0]['additional'] : [];
            if ($buyerRemark !== '') {
                $firstAdditional['buyer_remark'] = $buyerRemark;
            }
            if ($invoicePreference !== null) {
                $firstAdditional['invoice_preference'] = $invoicePreference;
            }
            if ($firstAdditional !== []) {
                $orderItems[0]['additional'] = $firstAdditional;
            }
        }

        $orderType = ($isRentalFlow && (in_array($request->input('from'), ['scene', 'custom_plan'], true) || ! empty($sceneContext['scene_id'])))
            ? 'plan'
            : $type;

        $computedEndDate = ($isRentalFlow && $parsedStart)
            ? $parsedStart->copy()->addDays($defaultRentDays)->format('Y-m-d')
            : '';

        return [
            'type'                   => $type,
            'is_custom'              => $isCustom,
            'is_skill'               => $isSkill,
            'order_type'             => $orderType,
            'customer'               => $customer,
            'channel'                => $channel,
            'base_currency'          => $baseCurrency,
            'scene_context'          => $sceneContext,
            'approval'               => $approval,
            'order_items'            => $orderItems,
            'preview_lines'          => $previewLines,
            'pending_merchant_locks' => $pendingMerchantLocks,
            'total'                  => $total,
            'total_qty'              => $totalQty,
            'total_deposit_cents'    => $totalDepositCents,
            'default_rent_days'      => $defaultRentDays,
            'start_date'             => $startDate,
            'end_date'               => $computedEndDate,
            'discount'               => $discount,
            'applied_rule_id'        => $appliedRuleId,
            'coupon_code'            => $couponCode,
            'coupon_valid'           => $couponValid,
            'coupon_message'         => $couponMessage,
            'buyer_remark'           => $buyerRemark,
            'invoice_preference'     => $invoicePreference,
        ];
    }

    protected function storeWithinTransaction(Request $request, bool $legacySingleAddress = false): JsonResponse
    {
        $calc = $this->resolveOrderCalculation($request, true);
        if ($calc instanceof JsonResponse) {
            return $calc;
        }

        $type = $calc['type'];
        $isCustom = $calc['is_custom'];
        $isSkill = $calc['is_skill'];
        $customer = $calc['customer'];
        $channel = $calc['channel'];
        $orderItems = $calc['order_items'];
        $pendingMerchantLocks = $calc['pending_merchant_locks'];
        $total = $calc['total'];
        $totalQty = $calc['total_qty'];
        $totalDepositCents = $calc['total_deposit_cents'];
        $discount = $calc['discount'];
        $appliedRuleId = $calc['applied_rule_id'];
        $couponCode = $calc['coupon_code'];
        $approval = $calc['approval'];
        $sceneContext = $calc['scene_context'];

        $email = $customer?->email ?? $request->input('email', 'guest@example.com');
        [$firstName, $lastName] = $this->splitName((string) $request->input('name'));

        $defaultCity = $isCustom ? '定制咨询' : ($isSkill ? '线上交付' : '');
        $defaultAddr = $isCustom ? '定制咨询(无交付地址)' : ($isSkill ? '虚拟技能授权交付' : '');
        $addressColumn = Schema::hasColumn('addresses', 'address') ? 'address' : 'address1';
        $address = [
            $addressColumn => trim((string) $request->input('address', '')) ?: $defaultAddr,
            'country'      => $request->input('country', 'CN'),
            'state'        => $request->input('state', ''),
            'city'         => trim((string) $request->input('city', '')) ?: $defaultCity,
            'postcode'     => $request->input('postcode', '100000'),
            'phone'        => $request->input('phone'),
            'email'        => $email,
            'first_name'   => $firstName,
            'last_name'    => $lastName,
        ];

        $data = [
            'order_type'            => $calc['order_type'],
            'customer_id'           => $customer?->id,
            'customer_type'         => $customer ? get_class($customer) : null,
            'customer_email'        => $email,
            'customer_first_name'   => $firstName,
            'customer_last_name'    => $lastName,
            'is_guest'              => ! $customer,
            'guest_key'             => $customer ? null : $this->guestKey($request),
            'channel_id'            => $channel->id,
            'channel_name'          => $channel->name ?? $channel->code ?? 'Default',
            'channel_type'          => \Webkul\Core\Models\Channel::class,
            'base_currency_code'    => $calc['base_currency'],
            'channel_currency_code' => $calc['base_currency'],
            'order_currency_code'   => $calc['base_currency'],
            'total_item_count'      => $totalQty,
            'total_qty_ordered'     => $totalQty,
            'grand_total'           => $total - $discount,
            'base_grand_total'      => $total - $discount,
            'sub_total'             => $total,
            'base_sub_total'        => $total,
            'tax_amount'            => 0,
            'base_tax_amount'       => 0,
            'shipping_amount'       => 0,
            'base_shipping_amount'  => 0,
            'discount_amount'       => $discount,
            'base_discount_amount'  => $discount,
            'coupon_code'           => $discount > 0 ? $couponCode : null,
            'applied_cart_rule_ids' => $appliedRuleId ? (string) $appliedRuleId : null,
            'shipping_method'       => '',
            'shipping_title'        => '',
            'payment'               => ['method' => 'cashondelivery', 'method_title' => 'Cash on Delivery'],
            'billing_address'       => $address + ['address_type' => \Webkul\Sales\Models\OrderAddress::ADDRESS_TYPE_BILLING],
            'shipping_address'      => $address + ['address_type' => \Webkul\Sales\Models\OrderAddress::ADDRESS_TYPE_SHIPPING],
            'items'                 => $orderItems,
        ];

        if (in_array($type, ['rent', 'buy'], true) && empty($sceneContext) && ! $request->filled('submission_key')) {
            return $this->fail(ApiErrorCode::ORDER_VALIDATION_FAILED, '缺少订单提交号，请刷新结算页重新确认。', 422);
        }

        // 旧实物下单只提交一份地址。保留后台发货需要的 order_shipping，标记其来自同一份输入。
        // 此来源只由旧入口指定，PC 的 DomesticEngine 和请求字段均不能自动设置它。
        if ($legacySingleAddress && in_array($type, ['buy', 'rent'], true) && empty($sceneContext)) {
            $data['shipping_address']['additional'] = json_encode(['source' => 'tob_single_address'], JSON_THROW_ON_ERROR);
        }

        $order = $this->orderRepository->create($data);
        if ($type === 'skill' && $total == 0 && $discount == 0 && (float) $order->grand_total === 0.0) {
            $order->status = 'processing';
            $order->save();
            app(\Webkul\Shop\Listeners\SkillDelivery::class)->afterOrderCreated($order->fresh());
        }
        if ($approval) {
            DB::table('merchant_price_approvals')->where('id', $approval->id)->update(['order_id' => $order->id]);
        }

        if ($pendingMerchantLocks !== []) {
            $hasMerchantOrders = Schema::hasTable('merchant_orders');
            $hasLockLedger = Schema::hasTable('merchant_inventory_locks');
            $extHasLockedStock = Schema::hasColumn('merchant_product_exts', 'locked_stock');
            $extHasVersion = Schema::hasColumn('merchant_product_exts', 'version');
            $shippingText = trim($request->input('city', '').' '.$request->input('address', ''));

            if (! $hasMerchantOrders) {
                throw new \RuntimeException('Missing merchant order storage');
            }
            $byProduct = collect($orderItems)->keyBy('product_id');
            foreach ($pendingMerchantLocks as $mLock) {
                $ext = $mLock['ext'];
                $isRentItem = $mLock['fulfillment_type'] === 'rental';
                MerchantLineTerms::reserve($mLock['terms']['sku'], $isRentItem, $mLock['qty']);
                $nextSellable = $isRentItem
                    ? (int) ($ext->sellable_stock ?? 0)
                    : max(0, (int) ($ext->sellable_stock ?? 0) - $mLock['qty']);
                $nextRentable = $isRentItem
                    ? max(0, (int) ($ext->rentable_stock ?? 0) - $mLock['qty'])
                    : (int) ($ext->rentable_stock ?? 0);
                $nextLocked = $extHasLockedStock
                    ? ((int) ($ext->locked_stock ?? 0) + $mLock['qty'])
                    : 0;

                $extPatch = $isRentItem
                    ? ['rentable_stock' => $nextRentable]
                    : ['sellable_stock' => $nextSellable];
                if ($extHasLockedStock) {
                    $extPatch['locked_stock'] = $nextLocked;
                }
                if ($extHasVersion) {
                    $extPatch['version'] = (int) ($ext->version ?? 1) + 1;
                }
                if (Schema::hasColumn('merchant_product_exts', 'updated_at')) {
                    $extPatch['updated_at'] = now();
                }
                DB::table('merchant_product_exts')->where('id', $ext->id)->update($extPatch);

                $mOrderNo = ($isRentItem ? 'RNT-' : 'ORD-').date('Ymd').'-'.strtoupper(Str::random(6));
                \Webkul\Shop\Models\MerchantOrder::create([
                    'order_no'             => $mOrderNo,
                    'bagisto_order_id'     => (int) $order->id,
                    'seller_id'            => (int) $ext->seller_id,
                    'shop_id'              => (int) $ext->shop_id,
                    'product_id'           => $mLock['product_id'],
                    'fulfillment_type'     => $mLock['fulfillment_type'],
                    'product_name'         => $mLock['product_name'],
                    'sku_code'             => $mLock['sku_code'],
                    'sku_id'               => $mLock['terms']['sku']?->id,
                    'rental_plan_id'       => $mLock['terms']['plan_id'],
                    'buyer_id'             => $customer?->id,
                    'buyer_name'           => mb_substr(trim((string) $request->input('name')), 0, 64),
                    'buyer_phone'          => mb_substr(trim((string) $request->input('phone')), 0, 32),
                    'shipping_address'     => mb_substr($shippingText, 0, 255),
                    'qty'                  => $mLock['qty'],
                    'rental_days'          => $mLock['days'],
                    'rental_start_at'      => $isRentItem ? ($mLock['start_date'] !== '' ? Carbon::createFromFormat('!Y-m-d', $mLock['start_date']) : now()) : null,
                    'rental_end_at'        => $isRentItem ? ($mLock['end_date'] !== '' ? Carbon::createFromFormat('!Y-m-d', $mLock['end_date']) : now()->addDays($mLock['days'])) : null,
                    'unit_price_cents'     => $mLock['unit_price_cents'],
                    'subtotal_cents'       => $mLock['subtotal_cents'],
                    'discount_cents'       => (int) round(($byProduct[$mLock['product_id']]['discount_amount'] ?? 0) * 100),
                    'deposit_cents'        => $mLock['deposit_cents'],
                    'damage_deduct_cents'  => 0,
                    'overdue_fee_cents'    => 0,
                    'refund_deposit_cents' => $mLock['deposit_cents'],
                    'status'               => \Webkul\Shop\Models\MerchantOrder::STATUS_PENDING_SHIPMENT,
                    'contract_no'          => null,
                    'contract_status'      => $isRentItem ? 'pending' : 'not_required',
                    'contract_signed_at'   => null,
                    'version'              => 1,
                ]);

                if ($hasLockLedger) {
                    \Webkul\Shop\Models\MerchantInventoryLock::create([
                        'seller_id'         => (int) $ext->seller_id,
                        'shop_id'           => (int) $ext->shop_id,
                        'product_id'        => $mLock['product_id'],
                        'action_type'       => $isRentItem ? 'rental_lock' : 'sale_lock',
                        'qty_change'        => -$mLock['qty'],
                        'sellable_after'    => $nextSellable,
                        'rentable_after'    => $nextRentable,
                        'locked_after'      => $nextLocked,
                        'maintenance_after' => (int) ($ext->maintenance_stock ?? 0),
                        'reference_no'      => $mOrderNo,
                        'reason'            => ($isRentItem ? 'C端/场景租赁下单锁定库存' : 'C端售卖下单锁定库存').' (商城单 '.$order->increment_id.')',
                        'actor_id'          => $customer?->id,
                    ]);
                }
            }
        }

        $totalDepositYuan = $totalDepositCents > 0 ? number_format($totalDepositCents / 100, 2, '.', '') : null;
        $firstSceneRental = $orderItems[0]['additional']['scene_rental'] ?? null;
        if ($firstSceneRental) {
            $firstSceneRental['total_qty'] = $totalQty;
            $firstSceneRental['deposit_yuan'] = $totalDepositYuan;
        }
        $firstRental = $orderItems[0]['additional']['rental'] ?? null;
        if ($firstRental) {
            $firstRental['total_qty'] = $totalQty;
            $firstRental['deposit_yuan'] = $totalDepositYuan;
        }

        $wechatPayEnabled = config('payment_gateways.gateways.wechat.production_safe') === true;
        $corporatePayEnabled = (bool) config('payment_gateways.corporate.enabled', true);
        $paymentMode = $wechatPayEnabled ? 'online'
            : (! config('payment_gateways.gateways.'.config('payment_gateways.default', 'mock').'.production_safe', false) ? 'offline' : 'online');

        return response()->json([
            'success'               => true,
            'order_id'              => $order->id,
            'increment_id'          => $order->increment_id,
            'order_type'            => $order->order_type,
            'grand_total'           => $order->grand_total,
            'sub_total'             => $order->sub_total,
            'discount'              => $discount,
            'coupon_code'           => $discount > 0 ? $couponCode : null,
            'status'                => $order->status,
            'deposit_yuan'          => $totalDepositYuan,
            'buyer_remark'          => $calc['buyer_remark'] !== '' ? $calc['buyer_remark'] : null,
            'invoice_preference'    => $calc['invoice_preference'],
            'payment_mode'          => $paymentMode,
            'wechat_pay_enabled'    => $wechatPayEnabled,
            'corporate_pay_enabled' => $corporatePayEnabled,
            'created_at'            => $order->created_at?->format('Y-m-d H:i:s'),
            'items_summary'         => array_map(fn ($pl) => [
                'product_id' => $pl['product_id'],
                'name'       => $pl['name'],
                'qty'        => $pl['qty'],
                'rent_days'  => $pl['rent_days'],
                'unit_price' => $pl['unit_price'],
                'total'      => $pl['line_total'],
                'sku_name'   => $pl['sku_name'],
                'plan_name'  => $pl['plan_name'],
            ], $calc['preview_lines']),
            'scene_rental'          => $firstSceneRental,
            'rental_info'           => $firstSceneRental ?: $firstRental,
        ]);
    }

    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (count($parts) >= 2) {
            $first = array_shift($parts);

            return [$first, implode(' ', $parts)];
        }

        return [$name !== '' ? $name : '未命名', '用户'];
    }
}
