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
        private ?string $unrestricted = null,
    ) {}

    public static function current(Request $request): ?self
    {
        if (! AdminInstallation::enabled()) {
            return null;
        }
        $admin = auth('admin')->user();
        if (! $admin) {
            return null;
        }
        $binding = AdminInstallation::verify($request);
        $access = self::resolve($binding, $admin);
        if (app()->bound(AdminHttp::class) && $access && $request->session()->get('regional.version') !== $access->version) {
            return null;
        }

        if ($access && $request->session()->has('regional.link')) {
            $market = AdminSessions::verify($access, $request);
            if (! $market) {
                return null;
            }
            return $access->forLink($market);
        }
        if ($binding->region === 'CN' && app()->bound(AdminHttp::class)) {
            return null;
        }

        return $access;
    }

    /** 仅使用本区模型。签发和变更在锁内复核，不能沿用上一次请求的角色。 */
    public static function resolve(AdminInstallation $binding, object $admin): ?self
    {
        if (! $admin->status || ! $admin->role) {
            return null;
        }
        $all = $admin->role->permission_type === 'all';
        $role = $admin->role->permissions;
        if (! $all && ($admin->role->permission_type !== 'custom' || ! is_array($role)
            || ! in_array('regional.enter', $role, true))) {
            return null;
        }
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

        return empty($scopes[$binding->region]) ? null
            : new self($binding, (int) $admin->id, $link->subject, (int) $link->auth_version, $scopes);
    }

    /** 仅作上下文对照，不作登录或写授权。授权范围或角色变化时旧页也会失效。 */
    public function fingerprint(): string
    {
        return hash_hmac('sha256', json_encode([$this->installation->issuer, $this->installation->region,
            $this->subject, $this->adminId, $this->version, $this->scopes], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function locked(): self
    {
        Deployment::require(DB::transactionLevel() > 0);
        $link = DB::table('admin_identity_links')->where('subject', $this->subject)->lockForUpdate()->first();
        $admin = \Webkul\User\Models\Admin::query()->whereKey($this->adminId)->lockForUpdate()->first();
        if ($admin) {
            $admin->setRelation('role', $admin->role()->lockForUpdate()->first());
        }
        $current = $link && $admin ? self::resolve($this->installation, $admin) : null;
        \Webkul\Shop\Services\Region\RegionalFailure::check($current !== null
            && $current->subject === $this->subject && hash_equals($this->unrestricted ?? $this->fingerprint(), $current->fingerprint()));

        if ($this->unrestricted) {
            // 与 AD04 同样先锁主体。读过权限后、取得写锁之前发生的撤销也必须阻断本次写入。
            \Webkul\Shop\Services\Region\RegionalFailure::check(DB::table('admin_switch_sessions')
                ->where(['ref' => request()->session()->get('regional.link'), 'subject' => $this->subject, 'direction' => 'received',
                    'market_key' => array_key_first($this->scopes[$this->installation->region]),
                    'local_version' => $this->version, 'session_hash' => AdminTickets::sessionHash(request())])
                ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->lockForUpdate()->first() !== null);
        }

        return $this->unrestricted ? $this : $current;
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

    public static function registered(string $route, string $permission): bool
    {
        $key = 'admin.regional.'.$route;

        return (config('admin.regional_acl', [])[$key] ?? null) === $permission
            && (config('admin_route_permissions.regional_routes', [])[$key][2] ?? null) === $permission;
    }

    public function management(): array
    {
        if (! $this->installation->grantsEnabled() || ! self::registered('grants.index', 'regional.grants.read')) {
            return [];
        }
        $allowed = [];
        foreach ($this->scopes as $region => $grants) {
            foreach ($grants as $code => $grant) {
                if (in_array('regional.grants.read', $grant['actions'], true)) {
                    $allowed[] = [$region, $code];
                }
            }
        }

        return $allowed;
    }

    public function forLink(string $market): self
    {
        $region = $this->installation->region;
        $grant = $this->scopes[$region][$market];
        $grant['actions'] = array_values(array_diff($grant['actions'], ['regional.switch']));

        return new self($this->installation, $this->adminId, $this->subject, $this->version,
            [$region => [$market => $grant]], $this->fingerprint());
    }

    public function destinations(?string $source = null): array
    {
        $here = $this->installation;
        $origin = $source ?? array_key_first($this->scopes[$here->region]);
        if (! $here->interactive() || ! self::registered('switch', 'regional.switch')
            || ! $this->allows($here->region, $origin, 'regional.switch')) {
            return [];
        }
        $other = $here->other();
        $eligible = [];
        foreach ($this->scopes[$other] ?? [] as $market => $grant) {
            if ($this->allows($other, $market, 'regional.switch')) {
                $eligible[] = [$other, $market];
            }
        }

        return $eligible ? ['markets' => $eligible, 'version' => $this->version, 'source' => $origin,
            'action' => $here->peer($other)['audience'].'/regional/v1/switch/accept'] : [];
    }

    public function mayExport(string $market): bool
    {
        $here = $this->installation;
        if (! $here->exports() || ! $this->allows($here->region, $market, 'regional.audit')
            || ! $this->allows($here->region, $market, 'regional.audit.export')
            || ! self::registered('audits', 'regional.audit')) {
            return false;
        }
        foreach (['create', 'status', 'file'] as $step) {
            if (! self::registered('exports.'.$step, 'regional.audit.export')) {
                return false;
            }
        }

        return true;
    }

    public function controls(?string $market = null): array
    {
        $options = [];
        $here = $this->installation;
        $edit = $here->canConfigure() && self::registered('markets', 'market.read')
            && self::registered('markets.update', 'market.configure');
        $audit = $here->grantsEnabled() && self::registered('audits', 'regional.audit');
        foreach ($this->scopes as $region => $grants) {
            foreach ($grants as $code => $grant) {
                if ($market !== null && ($here->region !== $region || $market !== $code)) {
                    continue;
                }
                if ($here->region === $region && $edit && $this->allows($region, $code, 'market.read')
                    && $this->allows($region, $code, 'market.configure')) {
                    $options[] = ['settings', $region, $code];
                }
                if ($audit && $this->allows($region, $code, 'regional.audit')) {
                    $options[] = ['audit', $region, $code];
                }
            }
        }

        return $options;
    }

    public function resourceAccess(string $market, string $action): bool
    {
        $here = $this->installation;

        return $here->resources($market, $action) && $this->allows($here->region, $market, 'resource.read')
            && self::registered('resources.index', 'resource.read')
            && ($action === 'read' || ($this->allows($here->region, $market, 'resource.pause')
                && self::registered('resources.pause', 'resource.pause')));
    }

    public function listingDesk(?string $active = null): array
    {
        $here = $this->installation;
        $markets = $active === null ? array_keys($this->scopes[$here->region]) : [$active];
        $desk = [];
        foreach ($markets as $market) {
            if (! $this->allows($here->region, $market, 'listing.read') || ! $here->listings($market, 'read')
                || ! self::registered('listings.index', 'listing.read')) {
                continue;
            }
            $row = ['market' => $market, 'region' => $here->region];
            foreach (['create', 'publish', 'withdraw'] as $step) {
                $row[$step] = $this->allows($here->region, $market, 'listing.'.$step)
                    && self::registered('listings.'.$step, 'listing.'.$step)
                    && ($step === 'withdraw' || $here->listings($market, 'write'));
            }
            $row['offers'] = $this->allows($here->region, $market, 'offer.read')
                && self::registered('offers.index', 'offer.read');
            $row['resources'] = $row['offers'] && $this->resourceAccess($market, 'read');
            $row['pause'] = $row['resources'] && $this->resourceAccess($market, 'pause');
            $prices = $here->prices($market);
            $row['prices'] = $row['offers'] && ($prices['read'] ?? false) === true
                && $this->allows($here->region, $market, 'pricing.read');
            $row['price'] = $row['prices'] && $here->region === 'INTL' && ($prices['write'] ?? false) === true
                && self::registered('offers.prices', 'pricing.write') && $this->allows($here->region, $market, 'pricing.write');
            $row['attach'] = $row['offers'] && $this->allows($here->region, $market, 'offer.create')
                && self::registered('offers.create', 'offer.create') && $here->listings($market, 'write');
            $desk[] = $row;
        }

        return $desk;
    }

    public function partnerDesk(?string $active = null): array
    {
        $here = $this->installation;
        $markets = $active === null ? array_keys($this->scopes[$here->region]) : [$active];
        $desk = [];
        foreach ($markets as $market) {
            if (! $this->allows($here->region, $market, 'partner.read') || ! $here->partnerPermission($market, 'read')
                || ! self::registered('partners.index', 'partner.read') || ! self::registered('partners.show', 'partner.read')) {
                continue;
            }
            $row = ['market' => $market, 'region' => $here->region, 'register' => $here->partnerPermission($market, 'register')];
            foreach (['create', 'review', 'capability'] as $step) {
                $row[$step] = $this->allows($here->region, $market, 'partner.'.$step)
                    && self::registered('partners.'.$step, 'partner.'.$step) && ($row['register'] || $step === 'review');
            }
            $desk[] = $row;
        }

        return $desk;
    }

    public function catalogDesk(?string $active = null): array
    {
        $here = $this->installation;
        $market = $here->masterMarket();
        if (! $market || ($active !== null && $active !== $market)
            || ! $this->allows($here->region, $market, 'catalog.master.read')
            || ! self::registered('masters.index', 'catalog.master.read') || ! self::registered('masters.show', 'catalog.master.read')) {
            return [];
        }
        $desk = ['market' => $market];
        foreach (['publish', 'withdraw'] as $action) {
            $key = 'catalog.master.'.$action;
            $desk[$action] = $here->catalogAction($action)
                && $this->allows($here->region, $market, $key) && self::registered('masters.'.$action, $key);
        }

        return $desk;
    }

    public static function header(Request $request): ?array
    {
        try {
            $access = self::current($request);
            if (! $access) {
                return null;
            }
            $context = $access->context();
            $context['manage'] = $access->management();
            $context['scope'] = $access->fingerprint();
            $context['destinations'] = $access->destinations();
            $context['controls'] = $access->controls();
            $context['listingDesk'] = $access->listingDesk();
            $context['partnerDesk'] = $access->partnerDesk();
            $context['catalogDesk'] = $access->catalogDesk();

            return count($context['allowed_regions']) > 1 || $context['manage'] || $context['controls'] || $context['catalogDesk'] || $context['partnerDesk'] || $context['listingDesk'] ? $context : null;
        } catch (Throwable) {
            // 附加上下文不可用只隐藏新入口。禁止在旧登录或页面渲染中访问海外服务。
            return null;
        }
    }
}
