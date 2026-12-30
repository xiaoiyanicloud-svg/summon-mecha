<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class BusinessScope
{
    public static function visible(?AdminAccess $actor, string $code, string $action, string $switch): bool
    {
        return $actor && $actor->allows($actor->installation->region, $code, $action)
            && in_array($code, explode(',', (string) getenv($switch, true)), true);
    }

    public static function market(AdminAccess $actor, Request $request, string $action, string $switch): object
    {
        $code = (string) $request->headers->get('X-Admin-Market');
        Guard::check(self::visible($actor, $code, $action, $switch)
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        $market = PartnerRules::market($actor->installation, $code);
        $request->attributes->set('pc.market', $market);

        return $market;
    }
}
