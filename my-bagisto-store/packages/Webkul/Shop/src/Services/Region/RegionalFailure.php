<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use RuntimeException;

final class RegionalFailure extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public static function check(bool $condition, int $status = 403, string $reason = 'ACTION_DENIED'): void
    {
        if (! $condition) {
            throw new self($status, $reason);
        }
    }
}
