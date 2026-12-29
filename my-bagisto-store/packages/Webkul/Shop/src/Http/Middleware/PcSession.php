<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionRuntime;

final class PcSession
{
    private const MINUTES = 90;

    public function __construct(
        private RegionRuntime $runtime,
        private Deployment $deployment,
        private Filesystem $files,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $market = $request->attributes->get('pc.market')->code;
        $name = '__Secure-pc-'.$market;
        $path = '/pc-api/v1/'.$market.'/';
        $scope = 'pc:'.$this->runtime->region.':'.$market.':';
        $writing = $request->getRealMethod() !== 'GET';
        $cookie = $request->cookies->get($name);
        if ($writing && ($cookie === null || $request->headers->get('Origin') !== $this->deployment->origin())) {
            return PcResponse::error($request, 403, 'CSRF_FAILED');
        }
        $id = null;
        if ($cookie !== null) {
            try {
                $payload = Crypt::decryptString($cookie);
            } catch (DecryptException) {
                return $this->expired($request, $name, $path);
            }
            if (! str_starts_with($payload, $scope) || ! preg_match('/^[A-Za-z0-9]{40}$/D', substr($payload, strlen($scope)))) {
                return $this->expired($request, $name, $path);
            }
            $id = substr($payload, strlen($scope));
        }
        $folder = config('session.files').DIRECTORY_SEPARATOR.$market;
        $this->files->ensureDirectoryExists($folder, 0700);
        Deployment::require(realpath($folder) === $folder && ! is_link($folder));
        $handler = new FileSessionHandler($this->files, $folder, self::MINUTES);
        $session = new EncryptedStore($name, $handler, app('encrypter'), $id, 'json');
        try {
            return Cache::lock($scope.hash('sha256', $session->getId()), 60)->block(3,
                function () use ($request, $session, $scope, $id, $name, $path, $writing, $next) {
                    $session->start();
                    if ($id !== null && $session->get('scope') !== $scope) {
                        return $this->expired($request, $name, $path);
                    }
                    if ($writing && ! hash_equals($session->token(), (string) $request->header('X-CSRF-TOKEN'))) {
                        return PcResponse::error($request, 403, 'CSRF_FAILED');
                    }
                    $session->put('scope', $scope);
                    $request->setLaravelSession($session);
                    $response = $next($request);
                    $session->save();
                    $response->headers->setCookie(Cookie::create($name, Crypt::encryptString($scope.$session->getId()),
                        time() + self::MINUTES * 60, $path, null, true, true, false, Cookie::SAMESITE_LAX));

                    return $response;
                });
        } catch (LockTimeoutException) {
            return PcResponse::error($request, 409, 'STATE_CONFLICT');
        }
    }

    private function expired(Request $request, string $name, string $path): Response
    {
        $response = PcResponse::error($request, 401, 'SESSION_EXPIRED');
        $response->headers->clearCookie($name, $path, null, true, true, Cookie::SAMESITE_LAX);

        return $response;
    }
}
