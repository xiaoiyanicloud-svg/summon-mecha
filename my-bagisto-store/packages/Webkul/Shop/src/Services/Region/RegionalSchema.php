<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

final class RegionalSchema
{
    public const REVISION = 'pc-1';

    public const BATCH = '2026_12_30_000001_create_regional_runtime';

    public static function checkVersion(PDO $pdo, string $revision): void
    {
        Deployment::require($revision === self::REVISION);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM migrations WHERE migration=?');
        $stmt->execute([self::BATCH]);
        Deployment::require((int) $stmt->fetchColumn() === 1);
        // 指定关键列，防止只复制单例和迁移日志就接流。零行业务读取。
        $pdo->query('SELECT code,channel_id,label_i18n,status,policy_rev FROM business_markets LIMIT 0');
        $pdo->query('SELECT ref,market_id,area_code,mode,valid_from,valid_to FROM service_areas LIMIT 0');
        $pdo->query('SELECT market_id,area_key,entry,flow,feature,enabled FROM market_features LIMIT 0');
    }

    public function apply(Deployment $deployment): array
    {
        Deployment::require(PHP_SAPI === 'cli' && app(RegionRuntime::class)->role === 'deploy'
            && $deployment->value('schema_rev') === self::REVISION);
        $lock = 'region:schema:'.substr(hash('sha256', $deployment->value('database')), 0, 32);
        Deployment::require((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS held', [$lock])->held === 1);
        try {
            $modules = $deployment->modules();
            RegionalModules::checkPlan($modules);
            Deployment::require(! $modules || (! $deployment->stagingRecovery()
                && $deployment->dictionary() === null
                && DB::table('migrations')->where('migration', self::BATCH)->exists()));
            $result = $this->install($deployment);
            if ($modules) {
                $result['modules'] = RegionalModules::apply($modules);
            }

            return $result;
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    private function install(Deployment $deployment): array
    {
        $manifest = require __DIR__.'/../../Database/RegionalBaseline.php';
        $required = array_map(static fn ($file) => basename($file, '.php'), $manifest);
        $installed = DB::table('migrations')->pluck('migration')->all();
        Deployment::require(! array_diff($required, $installed));
        $recorded = in_array(self::BATCH, $installed, true);
        $dictionary = $deployment->dictionary();
        $recovering = $deployment->stagingRecovery();
        Deployment::require(! $recovering || (! $recorded && $dictionary !== null));
        if ($dictionary !== null) {
            Deployment::require(! $recorded);
            RegionalDictionary::assertEmpty();
        } else {
            Deployment::require(DB::table('channels')->exists() && DB::table('currencies')->exists()
                && DB::table('locales')->exists());
        }
        if (! $recorded) {
            // MySQL DDL 会自动提交。部分失败不覆盖同名结构，也不推进标记。
            foreach (['region_identity', 'business_markets', 'service_areas', 'market_features'] as $table) {
                Deployment::require(! Schema::hasTable($table));
            }
            $file = __DIR__.'/../../Database/RegionalMigrations/'.self::BATCH.'.php';
            app('migrator')->run([$file], ['step' => true]);
        }
        self::checkVersion(DB::connection()->getPdo(), self::REVISION);
        $triggers = DB::selectOne("SELECT COUNT(*) AS total FROM information_schema.triggers
            WHERE trigger_schema=DATABASE() AND event_object_table='region_identity'
            AND trigger_name IN ('pc_identity_INSERT','pc_identity_UPDATE','pc_identity_DELETE')");
        Deployment::require((int) $triggers->total === 3);
        $expected = [
            'id' => 1, 'region' => $deployment->value('region'), 'instance_tag' => $deployment->value('uuid'),
            'environment' => $deployment->value('environment'), 'schema_rev' => self::REVISION,
        ];
        DB::transaction(static function () use ($recorded, $expected, $dictionary, $recovering) {
            if ($recorded) {
                // 已执行批次只能复核。不借“重跑”认可旧快照、残缺安装或未复核的实例。
                Deployment::require(DB::table('region_identity')->count() === 1
                    && DB::table('region_identity')->where($expected)->whereNotNull('verified_at')->exists());

                return;
            }
            if ($dictionary !== null) {
                RegionalDictionary::install($dictionary);
            }
            Deployment::require(DB::table('channels')->exists() && ! DB::table('region_identity')->exists());
            DB::table('region_identity')->insert($expected + ['verified_at' => $recovering ? null : gmdate('Y-m-d H:i:s')]);
        });

        return ['revision' => self::REVISION, 'baseline' => count($required), 'applied' => ! $recorded,
            'dictionary' => $dictionary !== null];
    }
}
