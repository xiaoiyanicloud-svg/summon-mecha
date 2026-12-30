<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class PricingTerms
{
    public static function policy(object $market, ?AdminInstallation $desk = null): ?array
    {
        $profiles = $desk ? [] : json_decode((string) getenv('PC_PRICE_MARKETS', true), true, 6);
        $policy = $desk ? $desk->prices($market->code) : ($profiles[$market->code] ?? null);
        if (! is_array($policy) || ($policy['read'] ?? false) !== true || ! Shape::uuid($policy['terms_ref'] ?? null)
            || ($policy['currency'] ?? null) !== $market->currency || ($policy['exponent'] ?? null) !== $market->exponent
            || ! preg_match('/^[A-Z]{3}$/D', $market->currency) || $market->exponent < 0 || $market->exponent > 6
            || ($market->runtime_region === 'CN' && ($market->currency !== 'CNY' || $market->exponent !== 2))
            || ($desk && $desk->region !== $market->runtime_region)
            || (app()->bound(Deployment::class) && ! app(Deployment::class)->acceptsCurrency($market->currency, $market->exponent))) {
            return null;
        }
        $code = DB::table('channel_currencies as cc')->join('currencies as c', 'cc.currency_id', '=', 'c.id')
            ->where(['cc.channel_id' => $market->channel_id, 'c.code' => $market->currency])->sharedLock()->value('c.code');

        return $code === $market->currency ? $policy : null;
    }

    public static function unit(string $flow): string
    {
        return match ($flow) {
            'rent' => 'unit_day',
            'buy', 'skills', 'parts' => 'unit',
            'develop', 'support' => 'project',
            default => throw new Guard(422, 'VALIDATION_FAILED'),
        };
    }

    public static function inquiry(string $flow): array
    {
        return ['kind' => 'inquiry', 'unit' => self::unit($flow), 'money' => null, 'deposit' => null,
            'tax_mode' => 'unknown', 'price_version' => null, 'valid_until' => null, 'scope' => null];
    }

    public static function money(object $market, ?int $amount): ?array
    {
        return $amount === null ? null : ['currency' => $market->currency,
            'exponent' => $market->exponent, 'amount_minor' => (string) $amount];
    }

    private static function minor(object $market, mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        Shape::fields($value, ['currency', 'exponent', 'amount_minor']);
        $digits = $value['amount_minor'];
        Shape::valid($value['currency'] === $market->currency && $value['exponent'] === $market->exponent
            && is_string($digits) && preg_match('/^(?:0|[1-9][0-9]{0,18})$/D', $digits)
            && (string) (int) $digits === $digits);

        return (int) $digits;
    }

    /** 运费和安装费按本次整行另计，金额已含相关税。商品税率只作用于货款，不含押金。 */
    public static function check(object $market, string $flow, array $doc, array $policy): array
    {
        Shape::fields($doc, ['version', 'price', 'tier', 'valid_from', 'valid_to', 'terms_ref', 'approval_ref']);
        Shape::valid(Shape::uuid($doc['approval_ref']) && $doc['terms_ref'] === $policy['terms_ref']
            && is_int($doc['version']) && $doc['version'] >= 0 && $doc['version'] < PHP_INT_MAX
            && is_string($doc['tier']) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $doc['tier']));
        $from = PartnerRules::date($doc['valid_from']);
        $to = PartnerRules::date($doc['valid_to']);
        Shape::valid($from < $to);
        $price = $doc['price'];
        Shape::fields($price, ['kind', 'unit', 'money', 'tax_mode', 'deposit', 'price_version', 'valid_until', 'scope']);
        Shape::valid($price['price_version'] === $doc['version'] + 1 && $price['valid_until'] === $doc['valid_to']
            && $price['unit'] === self::unit($flow) && in_array($price['kind'], ['inquiry', 'reference', 'transaction'], true)
            && in_array($price['tax_mode'], ['included', 'excluded', 'exempt', 'unknown'], true));
        $fees = $price['scope'];
        Shape::fields($fees, ['tax_bps', 'rounding', 'freight', 'installation']);
        $tax = $fees['tax_bps'];
        Shape::valid(match ($price['tax_mode']) {
            'exempt' => $tax === 0,
            'unknown' => $tax === null,
            default => is_int($tax) && $tax >= 0 && $tax <= 10000,
        });
        Shape::valid(in_array($fees['rounding'], ['half_up', 'down', null], true));
        $unit = self::minor($market, $price['money']);
        $deposit = self::minor($market, $price['deposit']);
        $freight = self::minor($market, $fees['freight']);
        $install = self::minor($market, $fees['installation']);
        Shape::valid($price['kind'] === 'inquiry' ? ($unit === null && $deposit === null) : ($unit !== null && $unit > 0));
        Shape::valid($price['kind'] !== 'transaction' || ($tax !== null && $fees['rounding'] !== null
            && $freight !== null && $install !== null && $deposit !== null));
        if ($price['kind'] === 'transaction') {
            self::totals($price, 1);
        }

        return ['version' => $price['price_version'], 'tier' => $doc['tier'], 'kind' => $price['kind'],
            'currency' => $market->currency, 'exponent' => $market->exponent, 'amount_minor' => $unit, 'deposit_minor' => $deposit,
            'unit' => $price['unit'], 'tax_mode' => $price['tax_mode'], 'tax_bps' => $tax, 'terms' => Shape::encode($fees),
            'terms_ref' => $doc['terms_ref'], 'valid_from' => $from, 'valid_to' => $to];
    }

    private static function checked(int|float $n): int
    {
        Guard::check(is_int($n) && $n >= 0, 422, 'AMOUNT_OUT_OF_RANGE');

        return $n;
    }

    /** 仅供已验证且仍有效的单行价目使用。乘法溢出直接失败，不使用浮点数补算。 */
    public static function totals(array $price, int $quantity, int $days = 1): array
    {
        $scope = $price['scope'] ?? null;
        Guard::check(($price['kind'] ?? null) === 'transaction' && $quantity > 0 && $days > 0
            && ($price['unit'] === 'unit_day' || $days === 1) && ($price['unit'] !== 'project' || $quantity === 1)
            && (in_array($price['tax_mode'] ?? null, ['included', 'exempt'], true)
                || (($price['tax_mode'] ?? null) === 'excluded' && isset($scope['tax_bps'], $scope['rounding'])))
            && isset($price['money']['amount_minor'], $price['deposit']['amount_minor'],
                $scope['freight']['amount_minor'], $scope['installation']['amount_minor']), 409, 'QUOTE_REQUIRED');
        $money = $price['money'];
        $goods = self::checked(self::checked((int) $money['amount_minor'] * $quantity) * $days);
        $deposit = self::checked((int) $price['deposit']['amount_minor'] * $quantity);
        $tax = 0;
        if ($price['tax_mode'] === 'excluded') {
            $bps = $scope['tax_bps'];
            $adjust = $scope['rounding'] === 'half_up' ? 5000 : 0;
            $tax = self::checked(intdiv($goods, 10000) * $bps + intdiv(($goods % 10000) * $bps + $adjust, 10000));
        }
        $shipping = $scope['freight']['amount_minor'];
        $service = $scope['installation']['amount_minor'];
        $due = self::checked($goods + $tax + (int) $shipping + (int) $service);

        return ['currency' => $money['currency'], 'exponent' => $money['exponent'], 'goods_minor' => (string) $goods,
            'discount_minor' => '0', 'tax_extra_minor' => (string) $tax, 'delivery_minor' => $shipping, 'service_minor' => $service,
            'order_due_minor' => (string) $due, 'deposit_separate_minor' => (string) $deposit,
            'funds_required_minor' => (string) self::checked($due + $deposit)];
    }
}
