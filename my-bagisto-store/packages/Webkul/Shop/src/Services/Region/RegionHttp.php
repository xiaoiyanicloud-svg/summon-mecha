<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RegionHttp
{
    private const READINESS = '/internal/region/v1/readiness';

    public static function handle(Application $app, Request $request): Response
    {
        $probe = $request->getRequestUri() === self::READINESS;
        $path = explode('?', $request->getRequestUri(), 2)[0];
        $customer = preg_match('~^/pc-api/v1/(?:markets|[a-z][a-z0-9-]{1,31}(?:/[A-Za-z0-9_-]+)+)$~D', $path);
        if (getenv('PC_REGION_ENABLED', true) !== 'true' || (! $probe && ! $customer)) {
            return self::hidden();
        }
        $permit = null;
        try {
            $deployment = Deployment::fromProcess();
            if ($probe ? ! self::authorized($request, $deployment) : ! self::customer($request, $deployment)) {
                return self::hidden();
            }
            $permit = RegionAdmission::acquire($deployment, $probe);
            if (! $permit) {
                return $probe ? self::readiness(null)
                    : PcResponse::error($request, 429, 'RATE_LIMITED')->header('Retry-After', '60');
            }
            $app->instance(Deployment::class, $deployment);
            $runtime = RegionRuntime::attach($app, $deployment, 'http');
            $app->instance('request', $request);
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();

            if ($probe) {
                return $runtime->run(static fn () => self::readiness($runtime));
            }

            return $runtime->run(static function () use ($kernel, $request) {
                // 包内还有商城、安装与后台兜底路由。只执行明确登记的区域组。
                try {
                    $route = Route::getRoutes()->match($request);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    return self::hidden();
                }
                if (! $route->named('region.pc.*')) {
                    return self::hidden();
                }
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);

                return $response->isRedirection() || $response->getStatusCode() >= 500
                    ? PcResponse::error($request, 503, 'REGION_UNAVAILABLE') : $response;
            });
        } catch (Throwable) {
            return $probe ? self::readiness(null) : PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        } finally {
            if ($permit !== null) {
                if ($app->resolved('db') && $app['db'] instanceof RegionalDatabase) {
                    $app['db']->disconnect('mysql');
                }
                $permit->release();
            }
        }
    }

    private static function customer(Request $request, Deployment $deployment): bool
    {
        if ($request->server->get('HTTP_HOST') !== $deployment->customerHost()
            || ! in_array($request->getRealMethod(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
            || ($request->getRealMethod() === 'GET' && $request->getContent() !== '')) {
            return false;
        }
        foreach (['authorization', 'x-internal-key', 'x-guest-key', 'x-scene-access', 'x-region',
            'x-http-method-override', 'forwarded', 'x-forwarded-host', 'x-forwarded-for', 'x-forwarded-proto'] as $key) {
            if ($request->headers->has($key)) {
                return false;
            }
        }

        return ! $request->headers->has('Origin') || $request->headers->get('Origin') === $deployment->origin();
    }

    private static function authorized(Request $request, Deployment $deployment): bool
    {
        if ($request->getRealMethod() !== 'GET' || $request->getContent() !== ''
            || $request->server->get('HTTP_HOST') !== $deployment->value('ops_host')
            || $request->cookies->count() || $request->query->count()) {
            return false;
        }
        foreach (['Cookie', 'Origin', 'X-Forwarded-Host', 'Forwarded', 'X-HTTP-Method-Override',
            'X-Guest-Key', 'X-Region', 'X-Internal-Key', 'X-Requested-With', 'Sec-Fetch-Site'] as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }
        $token = $request->headers->get('Authorization', '');
        if (! preg_match('/^RegionProbe ([a-f0-9]{64})$/D', $token, $match)) {
            return false;
        }
        $audience = 'ops:readiness:'.$deployment->value('region').':'.$deployment->value('ops_host');

        return hash_equals($deployment->value('probe_sha256'), hash('sha256', $audience.':'.$match[1]));
    }

    private static function readiness(?RegionRuntime $runtime): JsonResponse
    {
        $ok = $runtime !== null;

        return new JsonResponse([
            'ready'      => $ok,
            'schema_rev' => $runtime?->schema,
            'release'    => $runtime?->release,
            'checks'     => [['name' => 'runtime', 'ok' => $ok]],
        ], $ok ? 200 : 503, ['Cache-Control' => 'private, no-store']);
    }

    private static function hidden(): Response
    {
        return new Response('', 404, ['Cache-Control' => 'private, no-store']);
    }
}
