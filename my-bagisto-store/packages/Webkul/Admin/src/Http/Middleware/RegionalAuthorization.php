<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminHttp;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Region\PcResponse;

/** 只挂载在 A1 组。先比对真实方法、路由模板和两份登记，再验证岗位。资源约束仍由具体业务执行。 */
final class RegionalAuthorization
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $route = $request->route();
            $name = $route->getName();
            $rules = config('admin_route_permissions.regional_routes', []);
            $permission = config('admin.regional_acl', [])[$name] ?? null;
            $spec = $rules[$name] ?? [];
            $prefix = config('app.admin_url').'/regional/v1/';
            $request->attributes->set('pc.request_id', (string) Str::uuid());
            if (! AdminInstallation::enabled() || ! is_string($permission) || $permission === ''
                || count($spec) !== 3 || $spec[0] !== $request->getRealMethod()
                || $request->getMethod() !== $spec[0] || $route->uri() !== $prefix.$spec[1]
                || $spec[2] !== $permission || $request->headers->has('X-HTTP-Method-Override')) {
                return PcResponse::error($request, 403, 'ACTION_DENIED');
            }
            if ($name === 'admin.regional.switch.accept') {
                if ($permission !== 'regional.accept' || ! app()->bound(AdminHttp::class)) {
                    return PcResponse::error($request, 403, 'ACTION_DENIED');
                }
            } else {
                if ($spec[0] !== 'GET' && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost()) {
                    return PcResponse::error($request, 403, 'ACTION_DENIED');
                }
                $access = AdminAccess::current($request);
                if (! $access || ! self::canEnter($access, $permission)) {
                    if ($access && $access->installation->grantsEnabled()) {
                        $market = array_key_first($access->scopes[$access->installation->region]);
                        AdminAudit::append($access->subject, $market, $permission, 'request', null, 'denied',
                            'ACTION_DENIED', $request->attributes->get('pc.request_id'));
                    }

                    return PcResponse::error($request, 403, 'ACTION_DENIED');
                }
                $request->attributes->set(AdminAccess::class, $access);
            }
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }

        return $next($request);
    }

    private static function canEnter(AdminAccess $actor, string $permission): bool
    {
        foreach ($actor->scopes as $region => $grants) {
            if ($region !== $actor->installation->region
                && ! in_array($permission, ['regional.grants.read', 'regional.grants.write', 'regional.audit'], true)) {
                continue;
            }
            foreach ($grants as $grant) {
                if (in_array($permission, $grant['actions'], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
