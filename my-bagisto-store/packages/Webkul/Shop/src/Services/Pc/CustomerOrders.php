<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;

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
        $out = ['ref' => CustomerRecords::ref($market, 'orders', $row->id), 'display_no' => $row->increment_id,
            'flow' => $row->order_type ?? null, 'status' => $row->status, 'bucket' => $row->status,
            'payment_state' => $row->payment_status ?? null, 'fulfillment_state' => $row->shipping_status ?? null,
            'totals' => ['grand_total' => self::amount($row->grand_total, $currency, $exponent)],
            'placed_at' => $row->created_at, 'version' => CustomerRecords::version($row), 'allowed_actions' => []];
        if ($detail) {
            $out['lines'] = DB::table('order_items')->where('order_id', $row->id)->whereNull('parent_id')->orderBy('id')
                ->get()->map(fn ($line) => ['title' => $line->name, 'quantity' => $line->qty_ordered,
                    'total' => self::amount($line->total, $currency, $exponent)])->all();
            $destination = DB::table('addresses')->where(['order_id' => $row->id, 'address_type' => 'order_shipping'])->first();
            $out['delivery'] = $destination ? ['country' => $destination->country, 'city' => $destination->city] : null;
        }

        return $out;
    }

    public static function read(Request $request, object $market, object $customer, ?string $ref, array $input): array
    {
        $query = CustomerRecords::owned($market, $customer->id, 'orders');
        if ($ref) {
            Shape::valid($input === []);

            return self::project($market, CustomerRecords::locate($query, $market, 'orders', $ref), true);
        }
        Shape::valid(! array_diff(array_keys($input), ['bucket', 'flow', 'cursor', 'limit', 'from', 'to']));
        foreach (['from', 'to'] as $key) {
            if (isset($input[$key])) {
                Shape::valid(is_string($input[$key]) && preg_match('/^\d{4}-\d\d-\d\d$/D', $input[$key]));
                $query->whereDate('created_at', $key === 'from' ? '>=' : '<=', $input[$key]);
            }
        }
        if (isset($input['flow'])) {
            Shape::valid(is_string($input['flow']));
            $query->where('order_type', $input['flow']);
        }
        $counts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        if (isset($input['bucket'])) {
            Shape::valid(is_string($input['bucket']));
            $query->where('status', $input['bucket']);
        }

        return CustomerRecords::page($request, $query, 'orders.'.$customer->pc_ref, $input,
            fn ($row) => self::project($market, $row, false)) + ['counts' => $counts];
    }
}
