<?php

namespace Webkul\Installer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Webkul\Installer\Helpers\DatabaseManager;

class CanInstall
{
    /**
     * Handles Requests for Installer middleware.
     *
     * @return void
     */
    public function handle(Request $request, Closure $next)
    {
        $path = $request->getPathInfo();

        // SK04 是客户回执，按普通业务路由校验安装状态。保留原安装器入口和未安装时的重定向。
        $installer = Str::contains($path, '/install')
            && ! ($request->getRealMethod() === 'POST'
                && preg_match('~^/pc-api/v1/[a-z][a-z0-9-]{1,31}/entitlements/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/installation-report$~D', $path));

        if ($installer) {
            if ($this->isAlreadyInstalled() && ! $request->ajax()) {
                return redirect('/admin'); // 前台已停用：原 redirect()->route('shop.home.index')
            }
        } else {
            if (! $this->isAlreadyInstalled()) {
                return redirect()->route('installer.index');
            }
        }

        return $next($request);
    }

    /**
     * Application Already Installed.
     *
     * @return bool
     */
    public function isAlreadyInstalled()
    {
        if (file_exists(storage_path('installed'))) {
            return true;
        }

        if (app(DatabaseManager::class)->isInstalled()) {
            touch(storage_path('installed'));

            Event::dispatch('bagisto.installed');

            return true;
        }

        return false;
    }
}
