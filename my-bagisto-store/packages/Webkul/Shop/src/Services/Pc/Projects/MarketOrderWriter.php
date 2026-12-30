<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Pc\International\LocalMoney;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneOrderWriter;

/** 单次转换独占的适配器，不更改本区其它请求的基础币种和上下文。 */
final class MarketOrderWriter extends SceneOrderWriter
{
    private object $market;

    public static function forMarket(object $market): self
    {
        $writer = clone app(self::class);
        $writer->market = $market;

        return $writer;
    }

    protected function supportsCurrency(object $quote, int $channelId): bool
    {
        $m = $this->market;
        if ($m->runtime_region === 'CN') {
            return $m->exponent === 2 && $m->country === 'CN' && parent::supportsCurrency($quote, $channelId);
        }

        return $m->runtime_region === 'INTL' && $quote->currency === $m->currency && $m->channel_id === $channelId
            && preg_match('/^[A-Z]{2}$/D', $m->country) && $m->country !== 'CN'
            && (int) $quote->total_minor + (int) $quote->deposit_minor <= LocalMoney::limit($m)
            && DB::table('channels as c')->join('currencies as u', 'u.id', '=', 'c.base_currency_id')
                ->where(['c.id' => $channelId, 'u.code' => $m->currency])->sharedLock()->first(['c.id']) !== null;
    }

    protected function serviceCountry(): string
    {
        return $this->market->country;
    }

    protected function lineMoney(int $minor): string
    {
        return $this->market->runtime_region === 'CN' ? parent::lineMoney($minor) : LocalMoney::decimal($this->market, $minor);
    }

    protected function taxUnit(int $minor, int $quantity): string
    {
        if ($this->market->runtime_region === 'CN') {
            return parent::taxUnit($minor, $quantity);
        }
        Guard::check($quantity > 0 && $minor >= 0 && $minor <= LocalMoney::limit($this->market), 409, 'AMOUNT_OUT_OF_RANGE');
        $amount = intdiv($minor * 10 ** (4 - $this->market->exponent) + intdiv($quantity, 2), $quantity);

        return intdiv($amount, 10000).'.'.str_pad((string) ($amount % 10000), 4, '0', STR_PAD_LEFT);
    }
}
