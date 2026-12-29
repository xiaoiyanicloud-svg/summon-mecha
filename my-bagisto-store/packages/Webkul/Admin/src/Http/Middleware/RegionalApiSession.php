<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Middleware;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

/** 管理 API 保留原会话和 CSRF，继续使用上一个页面的登录及后退目标。 */
final class RegionalApiSession extends StartSession
{
    public function __construct(SessionManager $manager, Factory $cache)
    {
        parent::__construct($manager, static fn () => $cache);
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        // 只对新接口排除 GET 查询（包括被拒绝的查询）。
        if (! $request->routeIs('admin.regional.*')) {
            parent::storeCurrentUrl($request, $session);
        }
    }
}
