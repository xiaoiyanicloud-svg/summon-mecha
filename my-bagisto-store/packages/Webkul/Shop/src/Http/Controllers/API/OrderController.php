<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Webkul\Sales\Models\Order;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\Scenes\SceneLinkedOrderService;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryManager;

class OrderController extends APIController
{
    public function __construct(protected OperationLogger $oplog) {}

    /**
     * Order listings of the authenticated customer.
     */
    public function index(?Request $request = null): JsonResource
    {
        $request = $request ?? request();
        $customer = auth()->guard('customer')->user();

        return $this->paginateOrderScope(
            Order::query()->where('customer_id', $customer->id),
            $request
        );
    }

    /**
     * 游客订单列表：返回**本机**的游客单。
     *
     * ⚠ 这里原来只有 whereNull('customer_id') —— 那会把所有人的游客订单返回给任何一个访客,
     *   A 打开订单页能看到 B 的游客单。现在按 X-Guest-Key(前端首次生成后持久化)过滤。
     *
     * 没有带标识(或标识太短)时返回空列表而不是"全部":宁可让用户看不到,
     * 也不能继续把别人的订单暴露出来。
     */
    public function guestIndex(Request $request): JsonResource
    {
        $guestKey = $this->guestKey($request);

        if (! $guestKey) {
            return new JsonResource([
                'data' => [],
                'total' => 0,
                'current' => 1,
                'last_page' => 1,
                'has_more' => false,
                'counts' => $this->emptyStatusCounts(),
            ]);
        }

        // 支持 ?id={orderId} 拉取本机单笔游客订单完整详情(含地址与履约进度),无需破坏契约路由表
        if ($request->filled('id')) {
            $targetId = (int) $request->query('id');
            $single = $targetId > 0
                ? Order::query()
                    ->whereNull('customer_id')
                    ->where('guest_key', $guestKey)
                    ->whereKey($targetId)
                    ->with(['items', 'payment'])
                    ->first()
                : null;
            $formatted = $single ? $this->formatOrder($single, true) : null;

            return new JsonResource([
                'data' => $formatted ? [$formatted] : [],
                'detail' => $formatted,
                'total' => $formatted ? 1 : 0,
                'current' => 1,
                'last_page' => 1,
                'has_more' => false,
            ]);
        }

        return $this->paginateOrderScope(
            Order::query()->whereNull('customer_id')->where('guest_key', $guestKey),
            $request
        );
    }

    /**
     * 统一订单列表分页、筛选、检索、全量状态计数与履约概要批量预加载。
     */
    protected function paginateOrderScope(Builder $scopeQuery, Request $request): JsonResource
    {
        $perPage = max(1, min(50, (int) $request->query('limit', $request->query('per_page', 20))));
        $page = max(1, (int) $request->query('page', 1));
        $listQuery = (clone $scopeQuery)->with(['items']);
        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $listQuery->where(function ($sub) use ($like) {
                $sub->where('increment_id', 'like', $like)
                    ->orWhereExists(function ($itemQ) use ($like) {
                        $itemQ->select(DB::raw(1))
                            ->from('order_items')
                            ->whereColumn('order_items.order_id', 'orders.id')
                            ->where(function ($nameQ) use ($like) {
                                $nameQ->where('order_items.name', 'like', $like)
                                    ->orWhere('order_items.sku', 'like', $like);
                            });
                    });
            });
        }

        $buckets = $this->scopeBuckets((clone $listQuery)->withoutEagerLoads());
        $counts = array_replace($this->emptyStatusCounts(), array_count_values($buckets));
        $counts['total'] = count($buckets);
        $statusFilter = trim((string) $request->query('status', ''));
        $this->applyListStatusFilter($listQuery, $statusFilter, $buckets);

        $orders = $listQuery
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $orderIds = collect($orders->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $merchantSummaries = $this->preloadMerchantSummaries($orderIds);

        $data = $orders->through(function ($order) use ($merchantSummaries) {
            return $this->formatOrder($order, false, [
                'merchant' => $merchantSummaries[(int) $order->id] ?? null,
            ]);
        })->items();

        return new JsonResource([
            'data' => $data,
            'total' => $orders->total(),
            'current' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'has_more' => $orders->hasMorePages(),
            'counts' => $counts,
        ]);
    }

    protected function emptyStatusCounts(): array
    {
        return [
            'total' => 0,
            'scene' => 0,
            'pending' => 0,
            'confirm' => 0,
            'active' => 0,
            'completed' => 0,
            'cancelled' => 0,
        ];
    }

    /**
     * 按页面真实口径统计当前用户/本机游客的全部订单分状态计数（不受分页 20 条截断影响）。
     */
    protected function computeScopeCounts(Builder $scopeQuery): array
    {
        $counts = $this->emptyStatusCounts();
        foreach ($this->scopeBuckets($scopeQuery) as $bucket) {
            $counts['total']++;
            $counts[$bucket]++;
        }

        return $counts;
    }

    private function scopeBuckets(Builder $scopeQuery): array
    {
        $buckets = [];
        $rows = $scopeQuery->select('id', 'status', 'order_type')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $orderIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $merchantSummaries = $this->preloadMerchantSummaries($orderIds);
        $sceneOrderIds = [];
        if (Schema::hasTable('scene_order_links')) {
            $sceneOrderIds = DB::table('scene_order_links')
                ->whereIn('order_id', $orderIds)
                ->pluck('order_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();
        }

        if (Schema::hasTable('scene_order_parts')) {
            foreach (DB::table('scene_order_parts')->whereIn('order_id', $orderIds)->pluck('order_id') as $id) {
                $sceneOrderIds[$id] = true;
            }
        }
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $buckets[$id] = isset($sceneOrderIds[$id]) ? 'scene' : self::resolveListStatusBucket(
                $row->status, (string) $row->order_type, $merchantSummaries[$id]->status ?? null
            );
        }

        return $buckets;
    }

    public static function resolveListStatusBucket(string $orderStatus, string $orderType, ?string $merchantStatus): string
    {
        if ($orderType === 'custom') {
            return 'completed';
        }
        if (in_array($orderStatus, ['pending', 'pending_payment'], true)) {
            return 'pending';
        }
        if ($orderStatus === 'processing') {
            if ($merchantStatus !== null) {
                if (in_array($merchantStatus, ['partial', 'inspected', 'shipped', 'in_use', 'returning', 'returned', 'returned_inspecting'], true)) {
                    return 'active';
                }
                if ($merchantStatus === 'completed') {
                    return 'completed';
                }
                if ($merchantStatus === 'cancelled') {
                    return 'cancelled';
                }
            }

            return 'confirm';
        }
        if (in_array($orderStatus, ['completed', 'closed'], true)) {
            return 'completed';
        }
        if (in_array($orderStatus, ['canceled', 'fraud'], true)) {
            return 'cancelled';
        }

        return 'active';
    }

    protected function applyListStatusFilter(Builder $query, string $status, ?array $buckets = null): void
    {
        $status = $status === 'processing' ? 'confirm' : $status;
        if ($status !== 'total' && array_key_exists($status, $this->emptyStatusCounts())) {
            $buckets ??= $this->scopeBuckets(clone $query);
            $query->whereIntegerInRaw('orders.id', array_keys($buckets, $status, true));
        }
    }

    protected function preloadMerchantSummaries(array $orderIds): array
    {
        if (empty($orderIds) || ! Schema::hasTable('merchant_orders')) {
            return [];
        }

        $rows = DB::table('merchant_orders')
            ->whereIn('bagisto_order_id', $orderIds)
            ->orderBy('id')
            ->get(['bagisto_order_id', 'order_no', 'status', 'carrier', 'tracking_no', 'device_sn']);

        $map = [];
        foreach ($rows->groupBy('bagisto_order_id') as $oid => $children) {
            if ($children->count() === 1) {
                $map[$oid] = $children->first();
                continue;
            }
            $active = $children->pluck('status')->reject(fn ($state) => $state === 'cancelled')->unique();
            $state = $active->isEmpty() ? 'cancelled' : ($active->count() === 1 ? $active->first() : 'partial');
            $map[$oid] = (object) ['status' => $state];
        }

        return $map;
    }

    /**
     * Full order detail of the authenticated customer (with fallback for same-device pre-login guest order).
     */
    public function show(int $id): JsonResource
    {
        $customer = auth()->guard('customer')->user();
        $req = app()->bound('request') ? request() : null;
        $guestKey = $req ? $this->guestKey($req) : null;

        $order = Order::query()
            ->where('id', $id)
            ->where(function ($q) use ($customer, $guestKey) {
                $q->where('customer_id', $customer->id);
                if ($guestKey) {
                    $q->orWhere(function ($gq) use ($guestKey) {
                        $gq->whereNull('customer_id')->where('guest_key', $guestKey);
                    });
                }
            })
            ->with(['items', 'payment'])
            ->first();

        if (! $order) {
            return new JsonResource([
                'message' => 'Order not found.',
            ]);
        }

        return new JsonResource([
            'data' => $this->formatOrder($order, true),
        ]);
    }

    /**
     * Convert an order model into a frontend-friendly array.
     */
    protected function formatOrder(Order $order, bool $withDetails = false, array $preloaded = []): array
    {
        $firstSceneRental = null;
        $firstRental = null;
        $totalDepositCents = 0;
        $buyerRemark = null;
        $invoicePreference = null;

        foreach ($order->items as $orderItem) {
            $add = is_array($orderItem->additional ?? null) ? $orderItem->additional : [];
            if ($buyerRemark === null && isset($add['buyer_remark']) && trim((string) $add['buyer_remark']) !== '') {
                $buyerRemark = trim((string) $add['buyer_remark']);
            }
            if ($invoicePreference === null && ! empty($add['invoice_preference']) && is_array($add['invoice_preference'])) {
                $invoicePreference = $add['invoice_preference'];
            }
            if (! empty($add['scene_rental']) && is_array($add['scene_rental'])) {
                if ($firstSceneRental === null) {
                    $firstSceneRental = $add['scene_rental'];
                }
                if (! empty($add['scene_rental']['deposit_yuan'])) {
                    $totalDepositCents += (int) round(((float) $add['scene_rental']['deposit_yuan']) * 100);
                }
            } elseif (! empty($add['rental']) && is_array($add['rental'])) {
                if ($firstRental === null) {
                    $firstRental = $add['rental'];
                }
                if (! empty($add['rental']['deposit_yuan'])) {
                    $totalDepositCents += (int) round(((float) $add['rental']['deposit_yuan']) * 100);
                }
            }
        }

        if ($firstSceneRental !== null) {
            $firstSceneRental['total_qty'] = (int) ($order->items_qty ?: $order->total_qty_ordered ?: 1);
            if ($totalDepositCents > 0) {
                $firstSceneRental['deposit_yuan'] = number_format($totalDepositCents / 100, 2, '.', '');
            }
        }
        if ($firstRental !== null) {
            $firstRental['total_qty'] = (int) ($order->items_qty ?: $order->total_qty_ordered ?: 1);
            if ($totalDepositCents > 0) {
                $firstRental['deposit_yuan'] = number_format($totalDepositCents / 100, 2, '.', '');
            }
        }

        $data = [
            'id' => $order->id,
            'increment_id' => $order->increment_id,
            'is_guest' => (bool) $order->is_guest,
            'status' => $order->status,
            'status_label' => $order->status_label,
            'order_type' => $order->order_type,
            'created_at' => $order->created_at->format('Y-m-d H:i:s'),
            'items_count' => $order->items_count,
            'items_qty' => $order->items_qty,
            'grand_total' => $order->grand_total,
            'grand_total_formatted' => core()->formatPrice($order->grand_total),
            'sub_total' => $order->sub_total,
            'sub_total_formatted' => core()->formatPrice($order->sub_total),
            'tax_total' => $order->tax_total,
            'tax_total_formatted' => core()->formatPrice($order->tax_total),
            'shipping_amount' => $order->shipping_amount,
            'shipping_amount_formatted' => core()->formatPrice($order->shipping_amount),
            'discount_amount' => $order->discount_amount ?? 0,
            'coupon_code' => $order->coupon_code ?: null,
            'buyer_remark' => $buyerRemark,
            'invoice_preference' => $invoicePreference,
            'deposit_yuan' => $totalDepositCents > 0 ? number_format($totalDepositCents / 100, 2, '.', '') : null,
            'customer_name' => trim($order->customer_first_name.' '.$order->customer_last_name),
            'customer_email' => $order->customer_email,
            'scene_workflow' => app(SceneLinkedOrderService::class)->context((int) $order->id),
            'scene_rental' => $firstSceneRental,
            'rental_info' => $firstSceneRental ?: $firstRental,
        ];

        $merchantSummary = array_key_exists('merchant', $preloaded)
            ? $preloaded['merchant']
            : ($this->preloadMerchantSummaries([(int) $order->id])[(int) $order->id] ?? null);

        $fulfillmentLabels = [
            'partial' => '部分履约', 'inspected' => '已验机待完结',
            'pending_shipment'    => '待发货',
            'shipped'             => '已发货',
            'in_use'              => '租赁履约中',
            'returning'           => '归还途中',
            'returned'            => '已归还待验机',
            'returned_inspecting' => '归还验机中',
            'completed'           => '履约已完结',
            'cancelled'           => '已取消',
        ];
        $data['payment_mode'] = $data['scene_workflow'] ? 'scene'
            : (config('payment_gateways.gateways.wechat.production_safe') === true ? 'online'
                : (! config('payment_gateways.gateways.'.config('payment_gateways.default', 'mock').'.production_safe', false) ? 'offline' : 'online'));
        $data['wechat_pay_enabled'] = config('payment_gateways.gateways.wechat.production_safe') === true;
        $data['corporate_pay_enabled'] = (bool) config('payment_gateways.corporate.enabled', true);
        $data['payment_confirmed'] = $withDetails && Schema::hasTable('merchant_cash_records')
            && \Webkul\Shop\Services\Merchant\OrderFunds::paid($order);
        $data['payment_reviewing'] = $withDetails && \Illuminate\Support\Facades\Schema::hasTable('merchant_cash_records')
            && DB::table('merchant_cash_records')->where('active_key', 'order:'.$order->id)->where('state', 'pending')->exists();
        $data['fulfillment_status'] = $merchantSummary->status ?? null;
        $data['fulfillment_status_label'] = $merchantSummary && $merchantSummary->status
            ? ($fulfillmentLabels[$merchantSummary->status] ?? $merchantSummary->status)
            : null;
        $data['carrier'] = $merchantSummary->carrier ?? null;
        $data['tracking_no'] = $merchantSummary->tracking_no ?? null;

        // 技能单:把授权信息接进订单详情。
        // 「设备SN码」「交付方式」这两个字段订单详情页早就画好了,但一直没人赋值,永远显示「—」。
        // 一次查出整单授权按 order_item_id 索引,避免逐条目查库。
        $entitlements = collect();

        if ($order->order_type === 'skill') {
            $entitlements = SkillEntitlement::query()
                ->where('order_id', $order->id)
                ->with('device')
                ->get()
                ->keyBy('order_item_id');
        }

        $data['items'] = $order->items->map(function ($item) use ($entitlements) {
            $entitlement = $entitlements->get($item->id);
            $funded = $entitlement && $entitlement->isOrderPaid();
            $allowed = $entitlement?->canRevealLicense();

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'name' => $item->name,
                'sku' => $item->sku,
                'type' => $item->type,
                'qty_ordered' => $item->qty_ordered,
                'price' => $item->price,
                'price_formatted' => core()->formatPrice($item->price),
                'total' => $item->total,
                'total_formatted' => core()->formatPrice($item->total),
                'base_image' => $item->product?->base_image,
                'sku_id' => $item->additional['merchant_terms']['sku_id'] ?? null,
                'sku_name' => $item->additional['merchant_terms']['sku_name'] ?? null,
                'plan_id' => $item->additional['merchant_terms']['plan_id'] ?? null,
                'plan_name' => $item->additional['merchant_terms']['plan_name'] ?? null,
                // 下单瞬间的快照(技能单才有,其余类型为 null)
                'additional' => $item->additional,
                // 授权侧的真实状态
                'license_key' => $allowed ? $entitlement->license_key : null,
                'device_sn' => $entitlement?->device?->sn,
                'skill_status' => $entitlement && $entitlement->isUsable() && ! $allowed
                    ? ($funded ? 'blocked' : 'payment_pending') : $entitlement?->status,
            ];
        })->values();

        // 订单级的「设备SN码 / 交付方式」—— 取首个技能授权。多技能单目前展示第一条。
        $firstEntitlement = $entitlements->first();

        $data['sn_code'] = $firstEntitlement?->device?->sn;

        $data['delivery_method'] = $firstEntitlement
            ? app(SkillDeliveryManager::class)->label($firstEntitlement->delivery_channel)
            : null;

        if ($withDetails) {
            $data['billing_address'] = $order->billing_address ? $order->billing_address->toArray() : null;
            $shipping = $order->shipping_address?->toArray();
            // 老版手机详情的单地址订单只返回 billing_address。独立收货地址和未标记的历史订单保持原样。
            if ($shipping && json_decode((string) ($shipping['additional'] ?? ''), true) === ['source' => 'tob_single_address']) {
                $shipping['additional'] = null;
                $fields = array_flip(['first_name', 'last_name', 'company_name', 'email', 'phone', 'country',
                    'state', 'city', 'postcode', 'address', 'address1', 'address2']);
                if ($data['billing_address'] && array_intersect_key($shipping, $fields) === array_intersect_key($data['billing_address'], $fields)) {
                    $shipping = null;
                }
            }
            $data['shipping_address'] = $shipping;
            $data['payment'] = $order->payment ? $order->payment->toArray() : null;
            $corpCfg = (array) config('payment_gateways.corporate', []);
            $data['corporate_account'] = [
                'account_name' => (string) ($corpCfg['account_name'] ?? ''),
                'bank_name'    => (string) ($corpCfg['bank_name'] ?? ''),
                'account_no'   => (string) ($corpCfg['account_no'] ?? ''),
                'tax_id'       => (string) ($corpCfg['tax_id'] ?? ''),
                'notice'       => (string) ($corpCfg['notice'] ?? ''),
            ];
            $data['corporate_payment_notice'] = Schema::hasTable('order_corporate_payments')
                ? \Webkul\Shop\Models\OrderCorporatePayment::query()
                    ->where('order_id', $order->id)
                    ->orderByDesc('id')
                    ->first(['id', 'payer_name', 'bank_reference', 'amount_cents', 'transferred_at', 'remark', 'status', 'created_at'])
                    ?->toArray()
                : null;
            if (is_array($data['corporate_payment_notice'])) {
                $data['corporate_payment_notice']['amount_yuan'] = number_format(((int) $data['corporate_payment_notice']['amount_cents']) / 100, 2, '.', '');
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('merchant_orders')) {
                $mOrders = DB::table('merchant_orders')
                    ->where('bagisto_order_id', $order->id)
                    ->orderBy('id')
                    ->get();
                $units = Schema::hasTable('merchant_order_devices')
                    ? DB::table('merchant_order_devices')->whereIn('merchant_order_id', $mOrders->pluck('id'))
                        ->get(['merchant_order_id', 'serial', 'returned_at', 'inspection_result'])->groupBy('merchant_order_id')
                    : collect();
                $data['fulfillment_lines'] = $mOrders->map(fn ($line) => [
                    'order_no' => $line->order_no, 'product_id' => $line->product_id,
                    'status' => $line->status, 'devices' => $units->get($line->id, collect())->values(),
                    'handed_over_at' => $line->handed_over_at ?? null,
                ])->values();
                if ($mOrders->count() > 1) {
                    $data['fulfillment'] = ['status' => $merchantSummary->status];
                    $data['timeline'] = $mOrders->map(fn ($line) => [
                        'title' => $line->order_no.' · '.($fulfillmentLabels[$line->status] ?? $line->status)
                            .($line->tracking_no ? ' · '.$line->tracking_no : ''),
                        'time' => (string) $line->updated_at, 'done' => true,
                    ])->all();
                    $data['timeline'][count($data['timeline']) - 1]['isLast'] = true;
                } elseif ($mOrders->isNotEmpty()) {
                    $firstM = $mOrders->first();
                    $data['fulfillment'] = [
                        'merchant_order_no' => $firstM->order_no,
                        'status'            => $firstM->status,
                        'carrier'           => $firstM->carrier,
                        'tracking_no'       => $firstM->tracking_no,
                        'device_sn'         => $firstM->device_sn,
                        'contract_no'       => $firstM->contract_no,
                        'shipped_at'        => $firstM->shipped_at,
                        'returned_at'       => $firstM->returned_at,
                        'inspected_at'      => $firstM->inspected_at,
                        'completed_at'      => $firstM->completed_at,
                    ];
                    $timeline = [
                        ['title' => '订单已创建，锁定设备库存', 'time' => $order->created_at->format('Y-m-d H:i:s'), 'done' => true],
                    ];
                    if ($firstM->shipped_at) {
                        $shipDesc = '商家已出库发货';
                        if ($firstM->carrier || $firstM->tracking_no) {
                            $shipDesc .= '（'.trim(($firstM->carrier ?? '').' '.($firstM->tracking_no ?? '')).'）';
                        }
                        if ($firstM->device_sn) {
                            $shipDesc .= ' · SN: '.$firstM->device_sn;
                        }
                        $timeline[] = ['title' => $shipDesc, 'time' => (string) $firstM->shipped_at, 'done' => true];
                    }
                    if (! empty($firstM->handed_over_at)) {
                        $timeline[] = ['title' => '商家已登记交接凭证', 'time' => (string) $firstM->handed_over_at, 'done' => true];
                    }
                    if ($firstM->returned_at) {
                        $timeline[] = ['title' => '设备已登记归还待验机', 'time' => (string) $firstM->returned_at, 'done' => true];
                    }
                    if ($firstM->inspected_at) {
                        $timeline[] = ['title' => '归还验机定损已完成', 'time' => (string) $firstM->inspected_at, 'done' => true];
                    }
                    if ($firstM->completed_at) {
                        $timeline[] = ['title' => '订单履约已完结', 'time' => (string) $firstM->completed_at, 'done' => true];
                    } elseif (! empty($firstM->cancelled_at)) {
                        $timeline[] = ['title' => '订单已取消，库存已释放', 'time' => (string) $firstM->cancelled_at, 'done' => true];
                    }
                    $lastIdx = count($timeline) - 1;
                    $timeline[$lastIdx]['isLast'] = true;
                    $data['timeline'] = $timeline;
                }
            }

            // 非商家单（如技能单、自营单）基于订单自身真实时间戳输出客观节点，不伪造未发生节点
            if (empty($data['timeline'])) {
                $timeline = [
                    ['title' => '订单已提交', 'time' => $order->created_at->format('Y-m-d H:i:s'), 'done' => true],
                ];
                if (in_array($order->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_CLOSED], true)) {
                    $timeline[] = [
                        'title' => $order->order_type === 'skill' ? '技能订单状态已更新，请核对各项授权' : '订单已确认进入处理',
                        'time'  => $order->updated_at ? $order->updated_at->format('Y-m-d H:i:s') : $order->created_at->format('Y-m-d H:i:s'),
                        'done'  => true,
                    ];
                }
                if (in_array($order->status, [Order::STATUS_COMPLETED, Order::STATUS_CLOSED], true)) {
                    $timeline[] = [
                        'title' => '订单已完成',
                        'time'  => $order->updated_at ? $order->updated_at->format('Y-m-d H:i:s') : '',
                        'done'  => true,
                    ];
                } elseif ($order->status === Order::STATUS_CANCELED) {
                    $timeline[] = [
                        'title' => '订单已取消',
                        'time'  => $order->updated_at ? $order->updated_at->format('Y-m-d H:i:s') : '',
                        'done'  => true,
                    ];
                }
                $timeline[count($timeline) - 1]['isLast'] = true;
                $data['timeline'] = $timeline;
            }
        }

        return $data;
    }

    /**
     * 客户自助取消本人待处理订单(信任层:真实自助服务)。
     *
     * 登录用户按 customer_id 限定(同时兼容本机登录前创建的 X-Guest-Key 游客单);游客按 X-Guest-Key 限定。
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $guestKey = $this->guestKey($request);

        if (! $customer && ! $guestKey) {
            return $this->fail(ApiErrorCode::GUEST_KEY_REQUIRED, '订单不存在。', 200);
        }

        // 与支付回调及商家发货共享订单行锁。必须在拿到最新订单后重检归属、状态及关联商家出库状态。
        $outcome = DB::transaction(function () use ($id, $customer, $guestKey) {
            $query = Order::query()->whereKey($id);

            if ($customer) {
                $query->where(function ($q) use ($customer, $guestKey) {
                    $q->where('customer_id', $customer->id);
                    if ($guestKey) {
                        $q->orWhere(function ($gq) use ($guestKey) {
                            $gq->whereNull('customer_id')->where('guest_key', $guestKey);
                        });
                    }
                });
            } else {
                $query->whereNull('customer_id')->where('guest_key', $guestKey);
            }

            $order = $query->lockForUpdate()->first();

            if (! $order) {
                return ['order' => null, 'canceled' => false];
            }
            if (app(\Webkul\Shop\Services\Scenes\SceneLinkedOrderService::class)->context((int) $order->id)) {
                return ['order' => $order, 'canceled' => false, 'scene' => true];
            }

            if (! in_array($order->status, ['pending', 'pending_payment'], true)) {
                return ['order' => $order, 'canceled' => false];
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('merchant_cash_records')
                && DB::table('merchant_cash_records')->where('active_key', 'order:'.$id)->lockForUpdate()->exists()) {
                return ['order' => $order, 'canceled' => false];
            }
            // 同步锁检商家履约单：若商家已出库则禁止单方取消；若待发货则同步取消并原路释放锁定库存
            if (\Illuminate\Support\Facades\Schema::hasTable('merchant_orders')) {
                $mOrders = \Webkul\Shop\Models\MerchantOrder::query()
                    ->where('bagisto_order_id', $order->id)
                    ->orderBy('id')->lockForUpdate()
                    ->get();

                foreach ($mOrders as $mOrder) {
                    if (! in_array($mOrder->status, [
                        \Webkul\Shop\Models\MerchantOrder::STATUS_PENDING_SHIPMENT,
                        \Webkul\Shop\Models\MerchantOrder::STATUS_CANCELLED,
                    ], true)) {
                        return ['order' => $order, 'canceled' => false, 'shipped' => true];
                    }
                }

                $hasExtTable = \Illuminate\Support\Facades\Schema::hasTable('merchant_product_exts');
                if (! $hasExtTable && $mOrders->isNotEmpty()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['order' => '库存表缺失，暂无法取消。']);
                }
                $hasLockLedger = \Illuminate\Support\Facades\Schema::hasTable('merchant_inventory_locks');

                foreach ($mOrders as $mOrder) {
                    if ($mOrder->status !== \Webkul\Shop\Models\MerchantOrder::STATUS_PENDING_SHIPMENT) {
                        continue;
                    }
                    if ($hasExtTable) {
                        $ext = DB::table('merchant_product_exts')
                            ->where('seller_id', $mOrder->seller_id)
                            ->where('product_id', $mOrder->product_id)
                            ->lockForUpdate()
                            ->first();
                        if (! $ext || $ext->locked_stock < $mOrder->qty) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['order' => '锁定库存异常，已撤销本次操作，请联系客服。']);
                        }
                        if ($ext) {
                            $qty = max(1, (int) $mOrder->qty);
                            \Webkul\Shop\Services\Merchant\MerchantLineTerms::release($mOrder, $qty, 'cancel');
                            $nextLocked = max(0, (int) ($ext->locked_stock ?? 0) - $qty);
                            $nextRentable = $mOrder->fulfillment_type === 'rental'
                                ? ((int) ($ext->rentable_stock ?? 0) + $qty)
                                : (int) ($ext->rentable_stock ?? 0);
                            $nextSellable = $mOrder->fulfillment_type === 'rental'
                                ? (int) ($ext->sellable_stock ?? 0)
                                : ((int) ($ext->sellable_stock ?? 0) + $qty);

                            DB::table('merchant_product_exts')->where('id', $ext->id)->update([
                                'locked_stock'   => $nextLocked,
                                'rentable_stock' => $nextRentable,
                                'sellable_stock' => $nextSellable,
                                'version'        => (int) ($ext->version ?? 1) + 1,
                                'updated_at'     => now(),
                            ]);

                            if ($hasLockLedger) {
                                \Webkul\Shop\Models\MerchantInventoryLock::create([
                                    'seller_id'         => (int) $mOrder->seller_id,
                                    'shop_id'           => (int) $mOrder->shop_id,
                                    'product_id'        => (int) $mOrder->product_id,
                                    'action_type'       => 'cancel_release',
                                    'qty_change'        => $qty,
                                    'sellable_after'    => $nextSellable,
                                    'rentable_after'    => $nextRentable,
                                    'locked_after'      => $nextLocked,
                                    'maintenance_after' => (int) ($ext->maintenance_stock ?? 0),
                                    'reference_no'      => $mOrder->order_no,
                                    'reason'            => '买家取消商城订单，锁定库存原路释放 (商城单 '.$order->increment_id.')',
                                    'actor_id'          => $customer?->id,
                                ]);
                            }
                        }
                    }

                    $mOrder->status = \Webkul\Shop\Models\MerchantOrder::STATUS_CANCELLED;
                    $mOrder->cancel_party = 'buyer';
                    $mOrder->cancel_reason = '买家在商城端自助取消订单';
                    $mOrder->cancelled_at = now();
                    $mOrder->version = (int) $mOrder->version + 1;
                    $mOrder->save();
                }
            }

            $order->status = 'canceled';
            $order->save();

            // 撤销与取消在同一事务、同一订单锁内，避免付款并发重发授权。
            \Illuminate\Support\Facades\Event::dispatch('sales.order.cancel.after', $order);

            return ['order' => $order, 'canceled' => true];
        }, 3);

        $order = $outcome['order'];

        if (! $order) {
            return $this->fail(ApiErrorCode::ORDER_NOT_FOUND, '订单不存在。', 200);
        }

        if (! $outcome['canceled']) {
            if ($outcome['scene'] ?? false) {
                return response()->json(['code' => 'SCENE_CHANGE_REQUIRED', 'message' => '场景订单请进入交付项目提交取消申请，资源、费用与退款需分别核实。'], 409);
            }
            if ($outcome['shipped'] ?? false) {
                return $this->fail(ApiErrorCode::ORDER_NOT_CANCELABLE, '商家已出库或进入履约流程，请联系客服处理。', 200);
            }

            return $this->fail(ApiErrorCode::ORDER_NOT_CANCELABLE, '仅待处理订单可自助取消，请联系客服。', 200);
        }

        // X4 · 订单取消留痕。取消会**对称撤销技能授权**(M4),是一次会影响交付的资金/授权动作,
        //   此前 Shop 侧一处不留痕。用 log() 非 logOrFail:取消是用户的正当自助动作,
        //   审计写不进去不该让取消失败。
        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer?->id,
            'order.cancel',
            'order',
            $order->id,
            ['order_increment_id' => $order->increment_id, 'status' => 'canceled'],
            $request->ip(),
        );

        return response()->json([
            'success' => true,
            'message' => '订单已取消。',
            'status' => 'canceled',
        ]);
    }
}
