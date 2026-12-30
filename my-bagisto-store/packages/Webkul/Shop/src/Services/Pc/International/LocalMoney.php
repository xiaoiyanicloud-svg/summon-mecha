<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PricingTerms;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 仅用于国际成交和原订单 DECIMAL(12,4) 的精确适配。所有外部小单位保持字符串。 */
final class LocalMoney
{
    public const FIELDS = ['goods_minor', 'discount_minor', 'tax_extra_minor', 'delivery_minor', 'service_minor',
        'order_due_minor', 'deposit_separate_minor', 'funds_required_minor'];

    public static function limit(object $market): int
    {
        Guard::check($market->runtime_region === 'INTL' && is_int($market->exponent) && $market->exponent >= 0
            && $market->exponent <= 4 && preg_match('/^[A-Z]{3}$/D', $market->currency), 422, 'CURRENCY_UNSUPPORTED');

        return 10 ** (8 + $market->exponent) - 1;
    }

    public static function value(object $market, mixed $minor): int
    {
        $max = self::limit($market);
        Guard::check(is_string($minor) && preg_match('/^(0|[1-9][0-9]{0,11})$/D', $minor)
            && (int) $minor <= $max, 422, 'AMOUNT_OUT_OF_RANGE');

        return (int) $minor;
    }

    public static function parse(object $market, mixed $money, bool $positive = true): int
    {
        Shape::valid(is_array($money));
        Shape::fields($money, ['currency', 'exponent', 'amount_minor']);
        Guard::check($money['currency'] === $market->currency && $money['exponent'] === $market->exponent,
            422, 'CURRENCY_MISMATCH');
        $value = self::value($market, $money['amount_minor']);
        Guard::check(! $positive || $value > 0, 422, 'AMOUNT_OUT_OF_RANGE');

        return $value;
    }

    public static function format(object $market, int $value): array
    {
        return PricingTerms::money($market, self::value($market, (string) $value));
    }

    public static function decimal(object $market, int $value): string
    {
        self::value($market, (string) $value);
        $factor = 10 ** $market->exponent;
        $tail = $market->exponent ? str_pad((string) ($value % $factor), $market->exponent, '0', STR_PAD_LEFT) : '';

        return intdiv($value, $factor).'.'.str_pad($tail, 4, '0');
    }

    public static function fromDecimal(object $market, mixed $value): int
    {
        self::limit($market);
        Guard::check(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,4}))?$/D', $value, $m)
            && trim(substr($m[2] ?? '', $market->exponent), '0') === '', 422, 'AMOUNT_OUT_OF_RANGE');
        $digits = str_pad(substr($m[2] ?? '', 0, $market->exponent), $market->exponent, '0');

        return self::value($market, ltrim($m[1].$digits, '0') ?: '0');
    }

    public static function line(object $market, array $price, int $quantity, int $days): array
    {
        self::parse($market, $price['money'] ?? null);
        foreach ([$price['deposit'] ?? null, $price['scope']['freight'] ?? null, $price['scope']['installation'] ?? null] as $item) {
            self::parse($market, $item, false);
        }

        return self::total($market, [PricingTerms::totals($price, $quantity, $days)]);
    }

    public static function total(object $market, array $rows): array
    {
        Shape::valid(count($rows) >= 1 && count($rows) <= 250);
        $sums = array_fill_keys(self::FIELDS, 0);
        foreach ($rows as $row) {
            Guard::check(($row['currency'] ?? null) === $market->currency && ($row['exponent'] ?? null) === $market->exponent,
                422, 'CURRENCY_MISMATCH');
            foreach (self::FIELDS as $key) {
                $sums[$key] += self::value($market, $row[$key] ?? null);
                Guard::check($sums[$key] <= self::limit($market), 422, 'AMOUNT_OUT_OF_RANGE');
            }
            Guard::check($row['goods_minor'] - $row['discount_minor'] + $row['delivery_minor'] + $row['service_minor']
                + $row['tax_extra_minor'] === (int) $row['order_due_minor']
                && $row['order_due_minor'] + $row['deposit_separate_minor'] === (int) $row['funds_required_minor']
                && (int) $row['discount_minor'] <= (int) $row['goods_minor'], 409, 'AMOUNT_MISMATCH');
        }

        return ['currency' => $market->currency, 'exponent' => $market->exponent] + array_map('strval', $sums);
    }

    /** 按数量稳定分配余数，多次部分退货不重复取整。 */
    public static function share(int $total, int $units, int $offset, int $count): int
    {
        Guard::check($total >= 0 && $units > 0 && $offset >= 0 && $count > 0 && $count <= $units - $offset,
            422, 'QUANTITY_EXCEEDED');

        return intdiv($total, $units) * $count + max(0, min($count, ($total % $units) - $offset));
    }
}
