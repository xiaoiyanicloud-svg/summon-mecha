<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Sales\Models\OrderItem;
use Webkul\Sales\Repositories\OrderItemRepository;
use Webkul\Shop\Models\MerchantOrder;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;

/** 外部共售授权未开启时不读任何新增表。只使用原仓储预占、商家规格及锁账。 */
final class SharedInventory
{
    private static function binding(): ?array
    {
        $raw = getenv('PC_SHARED_INVENTORY', true);
        if (! $raw) {
            return null;
        }
        $rules = json_decode($raw, true, 6);
        if (($rules['region'] ?? null) !== 'CN' || ! Shape::uuid($rules['approval_ref'] ?? null)
            || ! is_string($rules['instance_tag'] ?? null)
            || ! preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $rules['instance_tag'])
            || ! is_array($rules['channels'] ?? null)
            || ! DB::table('region_identity')->where(['id' => 1, 'region' => 'CN', 'instance_tag' => $rules['instance_tag']])
                ->whereNotNull('verified_at')->exists()) {
            throw ValidationException::withMessages(['items' => '共售配置与本库身份不符，无法确认库存。']);
        }

        return $rules;
    }

    public static function admitted(int $channel, array $ids): bool
    {
        $enabled = self::binding()['channels'][$channel] ?? null;
        if (! is_array($enabled) || ! $ids) {
            return false;
        }
        foreach ($ids as $id) {
            if (! in_array($id, $enabled, true)) {
                return false;
            }
        }

        return true;
    }

    /** 原正式下单在 product_inventories 行锁内调用。已有 PC 占用才限制后续手机端订单。 */
    public static function available(int $channel, int $product, int $stock): int
    {
        if (! self::admitted($channel, [$product])) {
            return $stock;
        }
        $reserved = DB::table('product_ordered_inventories')->where(['channel_id' => $channel, 'product_id' => $product])
            ->lockForUpdate()->value('qty');
        if (! $reserved) {
            return $stock;
        }
        $active = DB::table('order_items as l')->join('pc_order_contexts as pc', 'l.order_id', '=', 'pc.order_id')
            ->where(['pc.channel_id' => $channel, 'pc.source' => 'pc.cn', 'l.product_id' => $product])
            ->whereRaw(DB::connection()->getQueryGrammar()->wrap('l.qty_ordered').' > COALESCE('
                .DB::connection()->getQueryGrammar()->wrap('l.qty_canceled').',0) + COALESCE('
                .DB::connection()->getQueryGrammar()->wrap('l.qty_shipped').',0) + COALESCE('
                .DB::connection()->getQueryGrammar()->wrap('l.qty_refunded').',0)')
            ->lockForUpdate()->first(['l.id']);

        return $active ? max(0, $stock - max(0, $reserved)) : $stock;
    }

    public static function unsettled(int $order, bool $includeAttempt = true): bool
    {
        $children = DB::table('merchant_orders')->where('bagisto_order_id', $order)->orderBy('id')->lockForUpdate()->pluck('id');
        $references = ['order:'.$order];
        foreach ($children as $id) {
            $references[] = 'merchant:'.$id;
            $references[] = 'deposit:'.$id;
        }

        if ($includeAttempt && \Webkul\Shop\Services\Region\RegionalModules::installed('pc.transfers')
            && DB::table('pc_bank_intents as i')->join('pc_order_contexts as c', 'c.id', '=', 'i.context_id')
                ->where('c.order_id', $order)->lockForUpdate()->first(['i.id'])) {
            return true;
        }

        return DB::table('merchant_cash_records')->whereIn('active_key', $references)->lockForUpdate()->first() !== null
            || DB::table('payment_transaction')->where('order_id', $order)->whereNotIn('status', ['failed', 'closed'])
                ->lockForUpdate()->first() !== null
            || DB::table('order_corporate_payments')->where('order_id', $order)->whereNotIn('status', ['rejected', 'cancelled'])
                ->lockForUpdate()->first() !== null;
    }

    /** 手机、商家和后台都发送此事件。前两者只回补商家仓，后台仓储可能已经释放了预占。 */
    public function afterCancelled(object $order): void
    {
        if (! self::binding()) {
            return;
        }
        $context = DB::table('pc_order_contexts')->where(['order_id' => $order->id, 'source' => 'pc.cn'])
            ->lockForUpdate()->first();
        if (! $context) {
            return;
        }
        $reject = static fn () => throw ValidationException::withMessages(['order' => '请先核实实际收款、履约和库存记录。']);
        if (DB::transactionLevel() < 1 || $order->status !== 'canceled' || $order->channel_id !== $context->channel_id
            || self::unsettled($order->id) || DB::table('merchant_orders')->where('bagisto_order_id', $order->id)
                ->where('status', '<>', MerchantOrder::STATUS_CANCELLED)->lockForUpdate()->first()) {
            $reject();
        }
        $items = OrderItem::query()->withoutEagerLoads()->where('order_id', $order->id)->orderBy('product_id')->lockForUpdate()->get();
        if ($items->count() !== DB::table('pc_order_line_snapshots')->where('context_id', $context->id)->count()) {
            $reject();
        }
        foreach ($items as $line) {
            if ($line->qty_shipped || $line->qty_invoiced || $line->qty_refunded || $line->parent_id || ! $line->product) {
                $reject();
            }
            if ((int) $line->qty_canceled === (int) $line->qty_ordered) {
                continue;
            }
            if ($line->qty_canceled || (int) $line->qty_to_cancel !== (int) $line->qty_ordered) {
                $reject();
            }
            if ($line->product->manage_stock) {
                DB::table('product_inventories')->where('product_id', $line->product_id)->orderBy('id')->lockForUpdate()->get();
                $reserved = DB::table('product_ordered_inventories')->where(['product_id' => $line->product_id,
                    'channel_id' => $context->channel_id])->lockForUpdate()->value('qty');
                if ($reserved < $line->qty_ordered) {
                    $reject();
                }
                app(OrderItemRepository::class)->returnQtyToProductInventory($line);
            }
            $line->qty_canceled = $line->qty_ordered;
            $line->save();
        }
        RentalAllocations::cancel($context);
        DB::table('pc_order_cancellations')->where('context_id', $context->id)->where('status', 'pending_review')
            ->update(['status' => 'canceled', 'released_at' => now('UTC')]);
    }
}
