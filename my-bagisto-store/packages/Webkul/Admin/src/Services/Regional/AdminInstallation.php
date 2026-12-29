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
    ) {}

    public static function enabled(): bool
    {
        return getenv('PC_ADMIN_REGION_SWITCH', true) === 'true' && config('admin.region_switch') === true;
    }

    public static function verify(Request $request): self
    {
        Deployment::require(self::enabled());
        $pin = json_decode((string) getenv('PC_ADMIN_DEPLOYMENT', true), true, 8, JSON_THROW_ON_ERROR);
        $origin = $request->getSchemeAndHttpHost();
        $local = app()->environment('testing') && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $origin);
        $dedicated = app()->bound(AdminHttp::class);
        Deployment::require(is_array($pin) && ($pin['region'] ?? null) === ($dedicated ? 'INTL' : 'CN')
            && ($dedicated ? app(RegionRuntime::class)->region === 'INTL' : ! app()->bound(RegionRuntime::class))
            && ($pin['environment'] ?? null) === app()->environment()
            && ($pin['origin'] ?? null) === $origin && ($local || $request->isSecure())
            && $request->server->get('HTTP_HOST') === $request->getHttpHost()
            && ($pin['key_sha256'] ?? null) === hash('sha256', (string) config('app.key'))
            && is_string($pin['issuer'] ?? null) && preg_match('/^[A-Za-z0-9.-]{1,80}$/D', $pin['issuer'])
            && is_array($pin['markets'] ?? null) && isset($pin['markets'][$pin['region']]));
        Deployment::require(! $request->headers->has('Origin') || $request->headers->get('Origin') === $origin);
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

        return new self($pin['region'], $pin['issuer'], $origin, $pin['markets']);
    }
}
