<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionalSchema;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 国内旧后台只复核既有的本地连接。仅保护新路由，不替换任何连接或会话。 */
final readonly class AdminInstallation
{
    private function __construct(
        public string $region,
        public string $issuer,
        public string $origin,
        public array $markets,
        private array $transfers,
        private array $marketPolicy,
        private array $catalog,
    ) {}

    public static function enabled(): bool
    {
        return getenv('PC_ADMIN_REGION_SWITCH', true) === 'true' && config('admin.region_switch') === true;
    }

    public static function verify(Request $request): self
    {
        Deployment::require(self::enabled());
        $pin = json_decode((string) getenv('PC_ADMIN_DEPLOYMENT', true), true, 8, JSON_THROW_ON_ERROR);
        $internal = app()->bound(\Webkul\Shop\Services\Region\StaffInternal::class);
        $origin = $internal ? ($pin['origin'] ?? '') : $request->getSchemeAndHttpHost();
        $local = app()->environment('testing') && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $origin);
        $dedicated = $internal || app()->bound(AdminHttp::class)
            || (PHP_SAPI === 'cli' && app()->bound(RegionRuntime::class) && app(RegionRuntime::class)->role === 'worker');
        Deployment::require(is_array($pin) && ($pin['region'] ?? null) === ($dedicated ? app(RegionRuntime::class)->region : 'CN')
            && ($dedicated || ! app()->bound(RegionRuntime::class))
            && ($pin['environment'] ?? null) === app()->environment()
            && ($pin['origin'] ?? null) === $origin && ($local || $request->isSecure())
            && $request->server->get('HTTP_HOST') === $request->getHttpHost()
            && ($pin['key_sha256'] ?? null) === hash('sha256', (string) config('app.key'))
            && is_string($pin['issuer'] ?? null) && preg_match('/^[A-Za-z0-9.-]{1,80}$/D', $pin['issuer'])
            && is_array($pin['markets'] ?? null) && isset($pin['markets'][$pin['region']]));
        $accepting = ! $internal && $dedicated && $request->getRealMethod() === 'POST'
            && $request->getRequestUri() === '/'.config('app.admin_url').'/regional/v1/switch/accept';
        Deployment::require($accepting || ! $request->headers->has('Origin') || $request->headers->get('Origin') === $origin);
        foreach (['X-Region', 'X-Internal-Key', 'X-Guest-Key', 'Authorization', 'X-Forwarded-Host',
            'Forwarded', 'X-Forwarded-Port', 'X-Forwarded-Proto', 'X-Forwarded-Prefix', 'X-HTTP-Method-Override'] as $header) {
            Deployment::require(! $request->headers->has($header));
        }
        foreach ($pin['markets'] as $zone => $codes) {
            Deployment::require(in_array($zone, ['CN', 'INTL'], true) && is_array($codes) && array_is_list($codes));
            foreach ($codes as $code) {
                Deployment::require(is_string($code) && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $code));
            }
        }
        $connection = DB::connection();
        Deployment::require($connection->getName() === 'mysql' && $connection->getReadPdo() === $connection->getPdo());
        $actual = $connection->selectOne('SELECT DATABASE() db, CURRENT_USER() account, @@server_uuid uuid, @@port port');
        Deployment::require($actual->db === ($pin['database'] ?? null) && (int) $actual->port === ($pin['port'] ?? null)
            && $actual->uuid === ($pin['uuid'] ?? null) && $actual->account === ($pin['account'] ?? null)
            && strtolower(explode('@', $actual->account)[0]) !== 'root'
            && DB::table('region_identity')->where(['id' => 1, 'region' => $pin['region'],
                'instance_tag' => $actual->uuid, 'environment' => $pin['environment'],
                'schema_rev' => RegionalSchema::REVISION])->whereNotNull('verified_at')->exists()
            && DB::table('region_identity')->count() === 1 && RegionalModules::installed('admin.access'));

        $install = new self($pin['region'], $pin['issuer'], $origin, $pin['markets'], $pin['transfers'] ?? [], $pin['market_policy'] ?? [], $pin['catalog'] ?? []);
        if ($accepting) {
            $other = $install->peer($install->other());
            Deployment::require($install->exchange() && $request->headers->get('Origin') === $other['source']);
        }

        return $install;
    }

    public static function forIntake(Deployment $pin, bool $localCatalog = false): self
    {
        return self::intake($pin, $localCatalog ? 'PC_CATALOG_LOCAL_DESK' : 'PC_CATALOG_DESK',
            $localCatalog ? 'region' : 'publisher_region', $localCatalog ? 'catalog.local' : 'catalog.records');
    }

    public static function forPartnerRecords(Deployment $pin): self
    {
        return self::intake($pin, 'PC_PARTNER_DESK', 'region', 'market.partners.'.strtolower($pin->value('region')));
    }

    private static function intake(Deployment $pin, string $deskName, string $regionKey, string $module, ?callable $policy = null): self
    {
        $region = $pin->value('region');
        $desk = json_decode((string) getenv($deskName, true), true, 4, JSON_THROW_ON_ERROR);
        Deployment::require(PHP_SAPI === 'cli' && app(RegionRuntime::class)->role === 'deploy' && ! $pin->stagingRecovery()
            && ($desk[$regionKey] ?? null) === $region && ($desk['environment'] ?? null) === $pin->value('environment')
            && is_string($desk['issuer'] ?? null) && preg_match('/^[A-Za-z0-9.-]{1,80}$/D', $desk['issuer'])
            && is_string($desk['market'] ?? null) && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $desk['market'])
            && RegionalModules::installed($module) && RegionalModules::installed('admin.transfers')
            && DB::table('region_identity')->where(['id' => 1, 'instance_tag' => $pin->value('uuid'), 'region' => $region,
                'schema_rev' => RegionalSchema::REVISION, 'environment' => $pin->value('environment')])
                ->whereNotNull('verified_at')->count() === 1 && DB::table('region_identity')->count() === 1);

        return new self($region, $desk['issuer'], '', [$region => [$desk['market']]], [], $policy ? $policy($desk) : [], []);
    }

    public static function forMarketRecords(Deployment $pin): self
    {
        return self::intake($pin, 'PC_MARKET_DESK', 'region', 'market.listings',
            static fn (array $desk): array => ['listings' => [$desk['market'] => [
                'read' => true,
                'write' => getenv('PC_MARKET_WEB_PUBLISH', true) === 'true',
            ]]]);
    }

    public function calendars(string $market): bool
    {
        return $this->resources($market, 'read') && ($this->marketPolicy['resources'][$market]['calendar'] ?? null) === true
            && RegionalModules::installed('market.calendars');
    }

    public function resources(string $market, string $action): bool
    {
        $policy = $this->marketPolicy['resources'][$market] ?? [];

        return in_array($action, ['read', 'pause'], true) && ($policy[$action] ?? null) === true
            && ($policy['read'] ?? null) === true && in_array($market, $this->markets[$this->region], true)
            && RegionalModules::installed('market.resources') && RegionalModules::installed('admin.transfers');
    }

    public function prices(string $market): ?array
    {
        $policy = $this->marketPolicy['prices'][$market] ?? null;

        return is_array($policy) && $this->listings($market, 'read') && ($this->region === 'CN'
            || RegionalModules::installed('market.prices')) ? $policy : null;
    }

    public function listings(string $market, string $step): bool
    {
        $policy = $this->marketPolicy['listings'][$market] ?? [];

        return in_array($step, ['read', 'write'], true) && ($policy[$step] ?? null) === true
            && in_array($market, $this->markets[$this->region], true) && RegionalModules::installed('market.listings')
            && RegionalModules::installed('catalog.local') && RegionalModules::installed('admin.transfers');
    }

    public function partnerPermission(string $market, string $action): bool
    {
        $policy = $this->marketPolicy['partners'][$market] ?? [];

        return in_array($action, ['read', 'register'], true) && ($policy[$action] ?? null) === true
            && in_array($market, $this->markets[$this->region], true)
            && RegionalModules::installed('market.partners.'.strtolower($this->region))
            && RegionalModules::installed('market.coverage') && RegionalModules::installed('admin.transfers');
    }

    public function localCatalog(): bool
    {
        return ($this->catalog['local_review'] ?? false) === true && RegionalModules::installed('catalog.local');
    }

    public function masterMarket(): ?string
    {
        $market = $this->catalog['market'] ?? null;

        return ($this->catalog['review'] ?? null) === true && ($this->catalog['publisher_region'] ?? null) === $this->region
            && is_string($market) && in_array($market, $this->markets[$this->region], true)
            && RegionalModules::installed('catalog.records') && RegionalModules::installed('catalog.versions')
            && RegionalModules::installed('admin.transfers') ? $market : null;
    }

    public function catalogAction(string $action): bool
    {
        return in_array($action, ['publish', 'withdraw'], true) && ($this->catalog[$action] ?? null) === true
            && $this->masterMarket() !== null && RegionalModules::installed('catalog.stream')
            && RegionalModules::installed('catalog.approval');
    }

    public function catalogCap(string $region): array
    {
        $values = $this->catalog['caps'][$region] ?? [];

        return is_array($values) && array_is_list($values) ? $values : [];
    }

    public function interactive(): bool
    {
        return ($this->transfers['interactive'] ?? false) === true && $this->signing() && $this->exchange();
    }

    public function exports(): bool
    {
        return ($this->transfers['audit_exports'] ?? false) === true && $this->grantsEnabled()
            && app()->bound(RegionRuntime::class) && RegionalModules::installed('admin.exports');
    }

    public function canConfigure(): bool
    {
        return ($this->marketPolicy['configure'] ?? false) === true && RegionalModules::installed('admin.transfers');
    }

    public function includesFeature(string $flow, string $feature): bool
    {
        $limits = $this->marketPolicy['caps'][$flow] ?? [];

        return is_array($limits) && array_is_list($limits) && in_array($feature, $limits, true)
            && (! app()->bound(RegionRuntime::class) || app(Deployment::class)->permitsFeature($flow, $feature));
    }

    public function grantsEnabled(): bool
    {
        return ($this->transfers['manage'] ?? false) === true && RegionalModules::installed('admin.transfers');
    }

    public function generation(): int
    {
        $generation = $this->transfers['generation'] ?? 0;
        Deployment::require(is_int($generation) && $generation > 0 && RegionalModules::installed('admin.transfers'));

        return $generation;
    }

    public function other(): string
    {
        return $this->region === 'CN' ? 'INTL' : 'CN';
    }

    public function exchange(): bool
    {
        return ($this->transfers['exchange'] ?? false) === true && RegionalModules::installed('admin.sessions');
    }

    public function signing(): bool
    {
        return ($this->transfers['issue'] ?? false) === true;
    }

    public function peer(string $region): array
    {
        Deployment::require(in_array($region, ['CN', 'INTL'], true) && $region !== $this->region);
        $entry = $this->transfers['peer'] ?? [];
        $origin = $entry['origin'] ?? null;
        $prefix = $entry['prefix'] ?? null;
        Deployment::require(($entry['region'] ?? '') === $region && is_string($prefix)
            && preg_match('/^[a-zA-Z0-9_-]+$/D', $prefix) && ! in_array(strtolower($prefix), ['api', 'sanctum'], true)
            && is_string($origin) && $origin !== $this->origin && strlen($origin.'/'.$prefix) <= 120
            && ((preg_match('~^https://[a-z0-9.-]+(?::[1-9][0-9]{0,4})?$~D', $origin)
                && filter_var($origin, FILTER_VALIDATE_URL) && parse_url($origin, PHP_URL_HOST) !== parse_url($this->origin, PHP_URL_HOST))
                || (app()->environment('testing') && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $origin))));

        $source = $entry['source_origin'] ?? $origin;
        Deployment::require(is_string($source) && $source !== $this->origin
            && ((preg_match('~^https://[a-z0-9.-]+(?::[1-9][0-9]{0,4})?$~D', $source)
                && filter_var($source, FILTER_VALIDATE_URL) && parse_url($source, PHP_URL_HOST) !== parse_url($this->origin, PHP_URL_HOST))
                || (app()->environment('testing') && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $source))));

        return ['origin' => $origin, 'source' => $source, 'prefix' => $prefix, 'audience' => $origin.'/'.$prefix];
    }
}
