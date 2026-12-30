<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\MarketDirectory;

final class MarketCeiling
{
    public const LEVELS = ['display' => 'display', 'consult' => 'inquiry', 'quote' => 'quote', 'order' => 'trade', 'fulfill' => 'full'];

    /** 同一份区域配置和市场、城市开关。中途缺级时不能跳到更高等级。 */
    public static function read(object $market, object $area, string $flow, ?AdminInstallation $desk = null): array
    {
        $enabled = MarketDirectory::approvedFeatures($market, $area,
            $desk ? $desk->includesFeature(...) : app(Deployment::class)->permitsFeature(...), true);
        $level = null;
        $missing = null;
        foreach (self::LEVELS as $key => $name) {
            if (! in_array($key, $enabled[$flow] ?? [], true)) {
                $missing = $key;
                break;
            }
            $level = $name;
        }

        return ['ceiling' => $level, 'blocked_at' => $missing, 'policy_rev' => $market->policy_rev];
    }
}
