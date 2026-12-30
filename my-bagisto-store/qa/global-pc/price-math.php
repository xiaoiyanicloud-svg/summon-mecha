<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Webkul\Shop\Services\Market\PricingTerms;
use Webkul\Shop\Services\Region\RegionalFailure;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2).'/packages/Webkul/Shop/src/Services/';
foreach (['Region/RegionalFailure', 'Catalog/MasterPayload', 'Market/PartnerRules', 'Market/PricingTerms'] as $class) {
    require_once $root.$class.'.php';
}

$cn = (object) ['currency' => 'CNY', 'exponent' => 2];
$money = static fn (int $n) => PricingTerms::money($cn, $n);
$rate = ['kind' => 'transaction', 'unit' => 'unit_day', 'money' => $money(12500),
    'tax_mode' => 'included', 'deposit' => $money(10000), 'price_version' => 1,
    'valid_until' => '2098-01-01T00:00:00Z', 'scope' => ['tax_bps' => 500,
        'rounding' => 'half_up', 'freight' => $money(1000), 'installation' => $money(0)]];
$check = static function (bool $ok): void {
    if (! $ok) {
        throw new \RuntimeException('PRICE_CALCULATION');
    }
};
$expected = ['currency' => 'CNY', 'exponent' => 2, 'goods_minor' => '75000', 'discount_minor' => '0',
    'tax_extra_minor' => '0', 'delivery_minor' => '1000', 'service_minor' => '0',
    'order_due_minor' => '76000', 'deposit_separate_minor' => '20000', 'funds_required_minor' => '96000'];
$check(PricingTerms::totals($rate, 2, 3) === $expected);
$proof = ['O' => $expected];
$yen = (object) ['currency' => 'JPY', 'exponent' => 0];
$proof['zero_exponent'] = PricingTerms::money($yen, 1200);
$check($proof['zero_exponent'] === ['currency' => 'JPY', 'exponent' => 0, 'amount_minor' => '1200']);
$rate['tax_mode'] = 'excluded';
foreach ([9 => '0', 10 => '1', 11 => '1', 9990 => '500', 10010 => '501'] as $minor => $tax) {
    $rate['money'] = $money($minor);
    $row = PricingTerms::totals($rate, 1);
    $check($row['tax_extra_minor'] === $tax);
    $proof['half_up'][$minor] = $tax;
}
$rate['scope']['rounding'] = 'down';
$check(PricingTerms::totals($rate, 1)['tax_extra_minor'] === '500');
$proof['down'] = '500';
$rate['tax_mode'] = 'exempt';
$rate['scope']['tax_bps'] = 0;
$rate['money'] = $money(PHP_INT_MAX - 11000);
$max = PricingTerms::totals($rate, 1);
$check($max['funds_required_minor'] === (string) PHP_INT_MAX);
$proof['boundary'] = $max['funds_required_minor'];
foreach ([
    'multiply' => [$rate, 2, 1, 'AMOUNT_OUT_OF_RANGE'],
    'add' => [['money' => $money(PHP_INT_MAX - 10999)] + $rate, 1, 1, 'AMOUNT_OUT_OF_RANGE'],
    'not_days' => [['unit' => 'unit'] + $rate, 1, 2, 'QUOTE_REQUIRED'],
    'project' => [['unit' => 'project'] + $rate, 2, 1, 'QUOTE_REQUIRED'],
    'reference' => [['kind' => 'reference'] + $rate, 1, 1, 'QUOTE_REQUIRED'],
    'unknown' => [['tax_mode' => 'unknown'] + $rate, 1, 1, 'QUOTE_REQUIRED'],
    'missing' => [['deposit' => null] + $rate, 1, 1, 'QUOTE_REQUIRED'],
] as $key => [$candidate, $count, $days, $expected]) {
    try {
        PricingTerms::totals($candidate, $count, $days);
        $check(false);
    } catch (RegionalFailure $error) {
        $check($error->reason === $expected);
        $proof['refused'][$key] = $error->reason;
    }
}
echo json_encode($proof, JSON_THROW_ON_ERROR).PHP_EOL;
