<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use DateTimeImmutable;
use DateTimeZone;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneTime;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

/** 计费日历固定为已核验服务地的自然日。占用边界统一转换为 UTC，左闭右开。 */
final class RentalWindow
{
    public static function days(string $zone, string $date, int $days, int $before = 0, int $after = 0): array
    {
        Guard::check($days > 0 && $days <= 366 && $before >= 0 && $after >= 0 && max($before, $after) <= 10080
            && preg_match('/^\d{4}-\d\d-\d\d$/D', $date) && in_array($zone, DateTimeZone::listIdentifiers(), true),
            422, 'INVALID_PERIOD');
        $tz = new DateTimeZone($zone);
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        Guard::check($first && $first->format('Y-m-d H:i:s') === $date.' 00:00:00', 422, 'INVALID_PERIOD');
        $end = $first->modify('+'.$days.' days');
        Guard::check($end->format('H:i:s') === '00:00:00' && (int) $first->diff($end)->days === $days,
            422, 'INVALID_PERIOD');
        try {
            $schedule = SceneTime::schedule(['timezone' => $zone, 'starts_at' => $first->format(DATE_ATOM),
                'ends_at' => $end->format(DATE_ATOM), 'buffer_before_minutes' => $before, 'buffer_after_minutes' => $after]);
        } catch (SceneWorkflowException $e) {
            throw new Guard(422, 'INVALID_PERIOD');
        }

        return $schedule + ['start_on' => $date, 'last_on' => $end->modify('-1 day')->format('Y-m-d'),
            'end_exclusive' => $end->format('Y-m-d'), 'billable_days' => $days];
    }
}
