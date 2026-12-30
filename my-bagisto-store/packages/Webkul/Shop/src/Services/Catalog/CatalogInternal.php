<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionAdmission;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalDatabase;
use Webkul\Shop\Services\Region\RegionalFailure;

final class CatalogInternal
{
    public static function handle(Application $app, Request $request): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $path = $request->getPathInfo();
        $read = $path === CatalogChannel::FEED;
        $hidden = new Response('', 404, $headers);
        if (getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_CATALOG_INTERNAL', true) !== 'true'
            || (! $read && $path !== CatalogChannel::RECEIPTS) || $request->getRealMethod() !== ($read ? 'GET' : 'POST')
            || $request->getMethod() !== $request->getRealMethod() || $request->cookies->count()
            || ($read ? ($request->getContent() !== '' || strlen($request->getRequestUri()) > 300)
                : (! $request->isJson() || $request->query->count() || strlen($request->getContent()) > 4096))) {
            return $hidden;
        }
        foreach (['Origin', 'Cookie', 'Authorization', 'Forwarded', 'Sec-Fetch-Site', 'Referer', 'X-Requested-With',
            'X-Forwarded-Host', 'X-Forwarded-For', 'X-Forwarded-Proto', 'X-Region', 'X-HTTP-Method-Override'] as $key) {
            if ($request->headers->has($key)) {
                return $hidden;
            }
        }
        $permit = null;
        try {
            $pin = Deployment::fromProcess();
            if ($request->server->get('HTTP_HOST') !== $pin->value('ops_host')
                || (! $request->isSecure() && $pin->value('environment') !== 'testing')) {
                return $hidden;
            }
            $permit = RegionAdmission::acquire($pin, false);
            if (! $permit) {
                return new Response('', 429, $headers);
            }
            $command = $read ? $request->query->all() : $request->json()->all();
            $consumer = $command['consumer'] ?? '';
            if (! in_array($consumer, ['CN', 'INTL'], true)) {
                return $hidden;
            }
            $auth = array_map(static fn ($key) => (string) $request->headers->get('X-Catalog-'.$key), ['Time', 'Nonce', 'Signature']);
            $service = CatalogChannel::load($pin, $consumer);
            $packet = $service->respond($path, $command, $auth, static function () use ($app, $request, $pin, $service, $path, $command) {
                $runtime = RegionRuntime::attach($app, $pin, 'http');
                $app->instance('request', $request);
                $app->make(Kernel::class)->bootstrap();

                return $runtime->run(static fn () => CatalogFeed::serve($service, $path, $command));
            });

            return new JsonResponse($packet, 200, $headers);
        } catch (RegionalFailure $e) {
            return $e->status === 403 ? $hidden : new JsonResponse(['error' => $e->reason], $e->status, $headers);
        } catch (Throwable) {
            return new Response('', 503, $headers);
        } finally {
            if ($permit) {
                if ($app->resolved('db') && $app['db'] instanceof RegionalDatabase) {
                    $app['db']->disconnect('mysql');
                }
                $permit->release();
            }
        }
    }
}
