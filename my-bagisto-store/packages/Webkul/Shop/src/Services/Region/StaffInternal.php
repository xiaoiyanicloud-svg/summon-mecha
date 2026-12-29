<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webkul\Admin\Services\Regional\AdminExchange;
use Webkul\Admin\Services\Regional\AdminInstallation;

final class StaffInternal
{
    public static function handle(Application $app, Request $request): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $path = $request->getRequestUri();
        $hidden = new Response('', 404, $headers);
        if (getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_ADMIN_INTERNAL', true) !== 'true'
            || $request->getRealMethod() !== 'POST' || $request->getMethod() !== 'POST' || ! $request->isJson()
            || ! in_array($path, [StaffChannel::EXCHANGE, StaffChannel::REVOKE], true)
            || $request->cookies->count() || strlen($request->getContent()) > 8192) {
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
            Deployment::require($permit !== null);
            $channel = StaffChannel::load($pin);
            $packet = $channel->serve($path, $request->json()->all(), static function ($command) use ($app, $request, $path, $pin) {
                $app->instance(self::class, new self);
                $runtime = RegionRuntime::attach($app, $pin, 'http');
                $app->instance('request', $request);
                $app->make(Kernel::class)->bootstrap();

                return $runtime->run(static function () use ($request, $path, $command) {
                    $install = AdminInstallation::verify($request);
                    Deployment::require($install->exchange());
                    $exchange = new AdminExchange($install);

                    return $path === StaffChannel::REVOKE ? $exchange->revoke($command) : $exchange->exchange($command);
                });
            });

            return new JsonResponse($packet, 200, $headers);
        } catch (RegionalFailure) {
            return $hidden;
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
