<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Pc\Orders\OrderGrouping;

final class CustomerOrders
{
    public static function amount(mixed $decimal, ?string $currency, int $exponent): ?array
    {
        if (! is_string($currency) || $exponent < 0 || $exponent > 8 || $decimal === null
            || ! preg_match('/^(\d+)(?:\.(\d+))?$/D', (string) $decimal, $m)) {
            return null;
        }
        $fraction = $m[2] ?? '';
        if (trim(substr($fraction, $exponent), '0') !== '') {
            return null;
        }
        $amount = ltrim($m[1].substr(str_pad($fraction, $exponent, '0'), 0, $exponent), '0');

        return ['currency' => $currency, 'exponent' => $exponent, 'amount_minor' => $amount === '' ? '0' : $amount];
    }


    public static function project(object $market, object $row, bool $detail): array
    {
        $currency = $row->order_currency_code;
        $exponent = $currency === $market->currency ? (int) $market->exponent : -1;
        $group = app(OrderGrouping::class)->classify([$row])[$row->id];
        $local = $market->runtime_region === 'CN' && $currency === 'CNY';
        $payment = null;
        if ($local) {
            $review = DB::table('merchant_cash_records')->where('active_key', 'order:'.$row->id)->where('state', 'pending')->exists();
            $payment = OrderFunds::paid($row) ? 'confirmed' : ($review ? 'reviewing' : 'unconfirmed');
        }
        $flow = match ($row->order_type) {
            'accessory' => 'parts', 'skill' => 'skills', default => $row->order_type,
        };
        $out = $group + ['ref' => CustomerRecords::ref($market, 'orders', $row->id), 'display_no' => $row->increment_id,
            'flow' => $flow, 'status' => $row->status, 'payment_state' => $payment, 'quantity' => (int) $row->total_qty_ordered,
            'totals' => ['grand_total' => self::amount($row->grand_total, $currency, $exponent),
                'discount' => self::amount($row->discount_amount ?? 0, $currency, $exponent)],
            'placed_at' => $row->created_at, 'version' => CustomerRecords::version($row), 'allowed_actions' => []];
        if ($detail) {
            $out['invoice_preference'] = null;
            $out['lines'] = [];
            foreach (DB::table('order_items')->where('order_id', $row->id)->whereNull('parent_id')->orderBy('id')->get() as $line) {
                $attributes = json_decode((string) $line->additional, true);
                if (is_array($attributes['invoice_preference'] ?? null)) {
                    $out['invoice_preference'] = 'registered';
                }
                $out['lines'][] = ['line_ref' => CustomerRecords::ref($market, 'order_items', $line->id),
                    'title' => $line->name, 'quantity' => (int) $line->qty_ordered, 'shipped' => (int) $line->qty_shipped,
                    'refunded' => (int) $line->qty_refunded, 'canceled' => (int) $line->qty_canceled,
                    'total' => self::amount($line->total, $currency, $exponent)];
            }
            $out['deposits'] = [];
            if ($local) {
                foreach (DB::table('merchant_orders')->where('bagisto_order_id', $row->id)
                    ->where('deposit_cents', '>', 0)->orderBy('id')->get() as $line) {
                    $out['deposits'][] = ['ref' => CustomerRecords::ref($market, 'merchant_orders', $line->id),
                        'amount' => ['currency' => 'CNY', 'exponent' => 2, 'amount_minor' => (string) $line->deposit_cents],
                        'confirmed' => OrderFunds::confirmed('deposit', $line->id, $line->deposit_cents),
                        'returned' => $line->refund_deposit_cents > 0 && OrderFunds::confirmed('deposit_return', $line->id, $line->refund_deposit_cents)];
                }
            }
            $destination = DB::table('addresses')->where(['order_id' => $row->id, 'address_type' => 'order_shipping'])->first();
            if (! $destination && $local) {
                // 旧 TOB 可能将同一收货地址同时写成两份账单地址。只有两份内容相同才展示。
                $locations = DB::table('addresses')->where(['order_id' => $row->id, 'address_type' => 'order_billing'])
                    ->limit(3)->get(['country', 'city', 'phone', 'address', 'state', 'postcode']);
                if ($locations->count() === 2 && (array) $locations[0] === (array) $locations[1]) {
                    $destination = $locations[0];
                }
            }
            $out['delivery'] = $destination ? ['country' => $destination->country, 'city' => $destination->city,
                'phone' => CustomerRecords::masked((object) ['email' => null, 'phone' => $destination->phone])['phone']] : null;
        }

        $out = Orders\OrderLedger::decorate($market, $row, $out);

        return $detail && $local ? Orders\DomesticAfterSales::details($market, $row, $out) : $out;
    }

    public static function dates(Builder $query, array $input): void
    {
        foreach (['from', 'to'] as $key) {
            if (isset($input[$key])) {
                $value = $input[$key];
                Shape::valid(is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/D', $value)
                    && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)));
                $query->where('created_at', $key === 'from' ? '>=' : '<', $key === 'from' ? $value
                    : (new \DateTimeImmutable($value))->modify('+1 day')->format('Y-m-d'));
            }
        }
        Shape::valid(! isset($input['from'], $input['to']) || $input['from'] <= $input['to']);
    }

    public static function read(Request $request, object $market, object $customer, ?string $ref, array $input): array
    {
        $query = CustomerRecords::owned($market, $customer->id, 'orders');
        if ($ref) {
            Shape::valid($input === []);

            return self::project($market, CustomerRecords::locate($query, $market, 'orders', $ref), true);
        }
        Shape::valid(! array_diff(array_keys($input), ['bucket', 'flow', 'cursor', 'limit', 'from', 'to']));
        self::dates($query, $input);
        if (isset($input['flow'])) {
            Shape::valid(is_string($input['flow']) && preg_match('/^[a-z][a-z_-]{0,39}$/D', $input['flow']));
            $query->where('order_type', ['parts' => 'accessory', 'skills' => 'skill'][$input['flow']] ?? $input['flow']);
        }
        $bucket = $input['bucket'] ?? 'total';
        Shape::valid(in_array($bucket, ['total', 'pending', 'confirm', 'active', 'completed', 'cancelled', 'scene'], true));
        $counts = app(OrderGrouping::class)->summarize($query, $bucket);

        return CustomerRecords::page($request, $query, 'orders.'.$customer->pc_ref, $input,
            fn ($row) => self::project($market, $row, false)) + ['counts' => $counts];
    }
}
