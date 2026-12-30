<?php

declare(strict_types=1);

use Webkul\Shop\Services\Pc\International\LocalMoney;
use Webkul\Shop\Services\Region\RegionalFailure;

return static function (): void {
    $require = static fn (bool $ok) => $ok ?: throw new LogicException('amount mismatch');
    $deny = static function (callable $run) {
        try {
            $run();
        } catch (RegionalFailure) {
            return;
        }
        throw new LogicException('invalid amount accepted');
    };
    foreach ([['JPY', 0], ['USD', 2], ['XTS', 4]] as [$code, $digits]) {
        $market = (object) ['runtime_region' => 'INTL', 'currency' => $code, 'exponent' => $digits];
        $last = 10 ** (8 + $digits) - 1;
        foreach ([0, 1, 99, 100, 101, $last] as $n) {
            $require(LocalMoney::fromDecimal($market, LocalMoney::decimal($market, $n)) === $n);
            $require(LocalMoney::parse($market, LocalMoney::format($market, $n), false) === $n);
        }
        $deny(fn () => LocalMoney::decimal($market, $last + 1));
        $deny(fn () => LocalMoney::fromDecimal($market, '1.'.str_repeat('0', $digits).'1'));
        $deny(fn () => LocalMoney::parse($market, ['currency' => 'ZZZ', 'exponent' => $digits, 'amount_minor' => '100']));
        $deny(fn () => LocalMoney::value($market, '01'));
    }
    $require(LocalMoney::share(100, 3, 0, 1) === 34 && LocalMoney::share(100, 3, 1, 2) === 66);
    $deny(fn () => LocalMoney::share(50, 3, 2, 2));
};
