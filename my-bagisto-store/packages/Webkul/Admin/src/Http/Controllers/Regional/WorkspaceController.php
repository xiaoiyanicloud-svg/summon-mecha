<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Webkul\Admin\DataGrids\Regional\MarketDataGrid;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminInstallation;

final class WorkspaceController
{
    public function login(Request $request): Response
    {
        if ($request->query->count()) {
            return response('', 400);
        }

        if (auth('admin')->check()) {
            if (AdminAccess::current($request)) {
                return redirect()->route('admin.regional.home', [], 303);
            }
            $this->invalidate($request);
        }

        if (AdminInstallation::verify($request)->region === 'CN') {
            return response()->view('admin::regional.closed');
        }

        return response()->view('admin::regional.login', ['failed' => false]);
    }

    public function authenticate(Request $request): Response
    {
        $guard = auth('admin');
        $credentials = $request->only('email', 'password');
        if ($request->query->count() || array_diff(array_keys($request->all()), ['_token', 'email', 'password'])
            || ! is_string($credentials['email'] ?? null) || ! is_string($credentials['password'] ?? null)
            || strlen($credentials['email']) > 254 || strlen($credentials['password']) > 512
            || ! filter_var($credentials['email'], FILTER_VALIDATE_EMAIL)) {
            return response('', 400);
        }
        if ($guard->check()) {
            return response('', 409);
        }
        if ($guard->attempt($credentials + ['status' => 1])) {
            $request->session()->regenerate(true);
            $installation = AdminInstallation::verify($request);
            $version = DB::table('admin_identity_links')->where(['admin_id' => $guard->id(),
                'issuer' => $installation->issuer, 'status' => 'active'])->whereNull('revoked_at')->value('auth_version');
            $request->session()->put('regional.version', (int) $version);
            if ($access = AdminAccess::current($request)) {
                return redirect()->route('admin.regional.home', [
                    'market' => array_key_first($access->scopes[$installation->region]),
                ], 303);
            }
            $this->invalidate($request);
        }

        return response()->view('admin::regional.login', ['failed' => true], 403);
    }

    public function home(Request $request): Response
    {
        if (! MarketsController::valid($request, ['lang', 'module'])
            || ! in_array($request->query->all()['lang'] ?? 'en', ['zh_CN', 'en', 'ja'], true)
            || ! is_string($request->query->all()['module'] ?? 'markets')) {
            return response('', 400);
        }
        $access = AdminAccess::current($request);
        if (! $access) {
            $this->invalidate($request);

            return redirect()->route('admin.regional.login', [], 303);
        }
        $request->attributes->set(AdminAccess::class, $access);
        $region = $access->installation->region;
        $markets = array_keys($access->scopes[$region]);
        $market = $request->query('market', $markets[0]);
        if (! in_array($market, $markets, true)) {
            return response('', 403);
        }
        $lang = $request->query('lang', $request->getPreferredLanguage(['zh_CN', 'ja', 'en']));
        app()->setLocale($lang);
        $modules = [];
        foreach (config('admin.regional_menu', []) as $item => $name) {
            $permission = config('admin.regional_acl', [])[$name] ?? null;
            if (is_string($permission) && $permission === (config('admin_route_permissions.regional_routes', [])[$name][2] ?? null)
                && $access->allows($region, $market, $permission)) {
                $modules[] = $item;
            }
        }
        $module = $request->query('module', $modules[0] ?? null);
        if ($module !== null && ! in_array($module, $modules, true)) {
            return response('', 403);
        }
        $grid = $module === 'markets' ? new MarketDataGrid($access, $market) : null;
        $scope = $access->fingerprint();

        return response()->view('admin::regional.home', [
            'destinations' => $access->destinations($market),
            'canExport' => $access->mayExport($market),
            'controls' => $access->controls($market),
            'listingDesk' => $access->listingDesk($market),
            'partnerDesk' => $access->partnerDesk($market),
            'catalogDesk' => $access->catalogDesk($market),
            'region' => $region, 'scope' => $scope, 'tableKey' => 'regional.'.hash('sha256', $scope.'|'.$market.'|'.$module),
            'manage' => array_values(array_filter($access->management(), fn ($pair) => $pair === [$region, $market])),
            'lang' => $lang, 'markets' => $markets, 'market' => $market, 'module' => $module, 'modules' => $modules,
            'listing' => $grid?->process(), 'columns' => $grid?->getColumns(), 'page' => (int) $request->query('page', 1),
        ]);
    }

    public function logout(Request $request): Response
    {
        $this->invalidate($request);

        return redirect()->route('admin.regional.login', [], 303);
    }

    private function invalidate(Request $request): void
    {
        auth('admin')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
