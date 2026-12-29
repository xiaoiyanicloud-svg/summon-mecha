<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;

/** 每次使用都重新核对本区身份、角色和授权。旧 all 仅满足本区角色条件。 */
final readonly class AdminAccess
{
    private function __construct(
        public AdminInstallation $installation,
        public int $adminId,
        public string $subject,
        public int $version,
        public array $scopes,
    ) {}

    public static function current(Request $request): ?self
    {
        if (! AdminInstallation::enabled()) {
            return null;
        }
        $admin = auth('admin')->user();
        if (! $admin || ! $admin->status || ! $admin->role) {
            return null;
        }
        $all = $admin->role->permission_type === 'all';
        $role = $admin->role->permissions;
        if (! $all && ($admin->role->permission_type !== 'custom' || ! is_array($role)
            || ! in_array('regional.enter', $role, true))) {
            return null;
        }
        $binding = AdminInstallation::verify($request);
        $link = DB::table('admin_identity_links')->where(['admin_id' => $admin->id, 'issuer' => $binding->issuer,
            'status' => 'active'])->whereNull('revoked_at')->first();
        if (! $link || ! Str::isUuid($link->subject) || $link->auth_version < 1) {
            return null;
        }
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $grants = DB::table('admin_region_grants')->where('subject', $link->subject)
            ->whereNull('revoked_at')->where('valid_from', '<=', $now)
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderBy('target_region')->orderBy('market_key')->get();
        $local = DB::table('business_markets')->whereIn('code', $binding->markets[$binding->region])->pluck('code')->all();
        $scopes = [];
        foreach ($grants as $grant) {
            $region = $grant->target_region;
            $market = $grant->market_key;
            if (! in_array($market, $binding->markets[$region] ?? [], true)
                || ($region === $binding->region && ! in_array($market, $local, true))
                || (int) $grant->approved_by === (int) $admin->id || $grant->grant_version < 1) {
                continue;
            }
            $spec = json_decode($grant->permissions, true, 8, JSON_THROW_ON_ERROR);
            $actions = $spec['actions'] ?? null;
            Deployment::require(($spec['schema'] ?? null) === 1 && is_array($actions) && array_is_list($actions));
            foreach ($actions as $action) {
                Deployment::require(is_string($action) && preg_match('/^[a-z][a-z0-9_.-]{1,95}$/D', $action));
            }
            $actions = array_values(array_unique($all ? $actions : array_intersect($actions, $role)));
            if (! in_array('regional.enter', $actions, true)) {
                continue;
            }
            $scopes[$region][$market] = ['actions' => $actions, 'version' => (int) $grant->grant_version];
        }

        if ($binding->region === 'INTL' && $request->session()->get('regional.version') !== (int) $link->auth_version) {
            return null;
        }

        return empty($scopes[$binding->region]) ? null
            : new self($binding, (int) $admin->id, $link->subject, (int) $link->auth_version, $scopes);
    }

    /** 仅作上下文对照，不作登录或写授权。授权范围或角色变化时旧页也会失效。 */
    public function fingerprint(): string
    {
        return hash_hmac('sha256', json_encode([$this->installation->issuer, $this->installation->region,
            $this->subject, $this->adminId, $this->version, $this->scopes], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function allows(string $region, string $market, string $action): bool
    {
        return in_array($action, $this->scopes[$region][$market]['actions'] ?? [], true);
    }

    public function context(): array
    {
        $current = $this->installation->region;
        $markets = $actions = [];
        $switch = false;
        foreach ($this->scopes[$current] as $grant) {
            $switch = $switch || in_array('regional.switch', $grant['actions'], true);
        }
        foreach ($this->scopes as $region => $grants) {
            foreach ($grants as $market => $grant) {
                if ($region !== $current && (! $switch || ! $this->allows($region, $market, 'regional.switch'))) {
                    continue;
                }
                $markets[$region][] = $market;
                $actions[$region][$market] = $grant['actions'];
            }
        }

        return ['current' => $current, 'allowed_regions' => array_keys($markets), 'markets' => $markets,
            'actions' => $actions, 'grant_version' => $this->version];
    }

    public static function header(Request $request): ?array
    {
        try {
            $context = self::current($request)?->context();

            return $context && count($context['allowed_regions']) > 1 ? $context : null;
        } catch (Throwable) {
            // 附加上下文不可用只隐藏新入口。禁止在旧登录或页面渲染中访问海外服务。
            return null;
        }
    }
}
