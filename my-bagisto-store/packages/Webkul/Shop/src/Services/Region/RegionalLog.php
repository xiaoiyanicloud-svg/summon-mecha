<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** 运行日志仅记录事件枚举和级别。令牌、原始请求、异常参数及堆栈不进入日志。 */
final class RegionalLog
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(static function (LogRecord $record): LogRecord {
            $event = $record->context['event'] ?? null;
            $label = in_array($event, ['resource_ready', 'resource_denied', 'job_completed', 'job_refused', 'job_failed'], true)
                ? $event : 'regional_event';

            return $record->with(message: $label, context: [], extra: []);
        });
    }
}
