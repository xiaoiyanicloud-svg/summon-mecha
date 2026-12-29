<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/** 队列只携带唤醒信号。应用重新从本区事务记录读取事实，不反序列化业务载荷或身份。 */
final class RegionalWake implements ShouldQueue, ShouldBeEncrypted
{
    public function __construct(public readonly array $signal) {}

    public static function from(array $payload): self
    {
        return new self(array_intersect_key($payload, array_flip([
            'event_id', 'target', 'market', 'purpose', 'schema_version', 'digest',
        ])));
    }

    public function handle(RegionRuntime $runtime, RegionalEvents $events): void
    {
        Deployment::require($runtime->role === 'worker');
        $runtime->run(function (RegionRuntime $runtime) use ($events) {
            $runtime->identify('worker:'.$runtime->region);
            $events->consume($this->signal);
        });
    }
}
