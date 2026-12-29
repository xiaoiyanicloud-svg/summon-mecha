<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RegionHttp
{
    private const READINESS = '/internal/region/v1/readiness';

    public static function handle(Application $app, Request $request): Response
    {
        if (getenv('PC_REGION_ENABLED', true) !== 'true' || $request->getRequestUri() !== self::READINESS) {
            return self::hidden();
        }
        try {
            $deployment = Deployment::fromProcess();
            if (! self::authorized($request, $deployment)) {
                return self::hidden();
            }
            $runtime = RegionRuntime::attach($app, $deployment, 'http');
            $app->instance('request', $request);
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();

            return $runtime->run(static fn () => self::readiness($runtime));
        } catch (Throwable) {
            return self::readiness(null);
        }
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
