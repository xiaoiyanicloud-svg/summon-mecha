<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Foundation\Application;

/** 仅独立入口装配。每项挂载的身份来自运维登记，业务进程不得自行创建或修补标记。 */
final readonly class RegionalResources
{
    private const SLOTS = [
        'cache', 'locks', 'sessions', 'files', 'search', 'knowledge', 'logs', 'monitor',
        'schedule', 'backup', 'views', 'exports',
    ];

    private function __construct(
        private array $paths,
        public string $namespace,
        public string $downloadHost,
    ) {}

    public static function configure(Application $app, Deployment $pin): void
    {
        $cfg = $app['config'];
        $data = $pin->resources();
        $root = $data['root'];
        $bindings = $data['bindings'];
        $scope = 'pc.'.$pin->value('environment').'.'.strtolower($pin->value('region'));
        Deployment::require($root !== '' && $root === $cfg['pc.resource_root']
            && $data['download_host'] === $cfg['pc.download_host'] && realpath($root) === $root
            && ! is_link($root) && basename($root) === $scope && is_dir($root)
            && count($bindings) === count(self::SLOTS)
            && empty($cfg['app.previous_keys']) && $cfg['queue.default'] === 'database'
            && $cfg['cache.default'] === 'file' && $cfg['session.driver'] === 'file'
            && ! $app->resolved('cache') && ! $app->resolved('session') && ! $app->resolved('filesystem')
            && ! $app->resolved('queue'));
        $paths = [];
        $seen = [];
        foreach (self::SLOTS as $name) {
            $path = $root.DIRECTORY_SEPARATOR.$name;
            $marker = $path.DIRECTORY_SEPARATOR.'.region-pin';
            $digest = $bindings[$name] ?? null;
            Deployment::require(is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest)
                && ! isset($seen[$digest]) && ! is_link($path) && realpath($path) === $path
                && is_dir($path) && is_writable($path) && is_file($marker) && ! is_link($marker)
                && realpath($marker) === $marker && filesize($marker) <= 512
                && hash_equals($digest, hash_file('sha256', $marker)));
            $record = explode("\n", (string) file_get_contents($marker));
            Deployment::require(count($record) === 4 && $record[0] === $scope && $record[1] === $pin->value('uuid')
                && $record[2] === $name && preg_match('/^[a-f0-9]{32}$/D', $record[3]));
            $seen[$digest] = true;
            $paths[$name] = $path;
        }
        $resources = new self($paths, $scope, $data['download_host']);
        $app->instance(self::class, $resources);
        $resources->bind($app);
    }

    private function bind(Application $app): void
    {
        $paths = $this->paths;
        $store = static fn ($base, $locks) => ['driver' => 'file', 'path' => $base, 'lock_path' => $locks];
        $disks = [];
        foreach (['files', 'knowledge', 'search', 'exports'] as $slot) {
            $disks[$slot] = ['driver' => 'local', 'root' => $paths[$slot], 'visibility' => 'private',
                'directory_visibility' => 'private', 'serve' => false, 'throw' => true];
        }
        $queue = ['driver' => 'database', 'connection' => 'mysql', 'table' => 'jobs',
            'queue' => $this->namespace.'.events', 'retry_after' => 90, 'after_commit' => true];
        $app['config']->set([
            'cache.stores' => ['file' => $store($paths['cache'], $paths['locks']),
                'schedule' => $store($paths['schedule'], $paths['schedule'])],
            'cache.prefix' => $this->namespace.'.',
            'cache.limiter' => 'file',
            'session.files' => $paths['sessions'],
            'session.encrypt' => true,
            'session.cookie' => '__Host-'.str_replace('.', '-', $this->namespace),
            'session.domain' => null,
            'session.secure' => true,
            'session.http_only' => true,
            'session.path' => '/',
            'session.same_site' => 'lax',
            'session.store' => 'file',
            'session.connection' => null,
            'filesystems' => ['default' => 'files', 'disks' => $disks, 'links' => []],
            // 区域进程只从当前区域已校验的私有文件目录复核商业许可凭据。
            'skill_delivery.asset_disk' => 'files',
            'queue.connections' => ['database' => $queue],
            'queue.batching' => ['database' => 'mysql', 'table' => 'job_batches'],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs'],
            'view.compiled' => $paths['views'],
            'database.redis' => [],
            'logging' => [
                'default' => 'regional',
                'deprecations' => ['channel' => 'regional', 'trace' => false],
                'channels' => [
                    'regional' => ['driver' => 'single', 'path' => $paths['logs'].DIRECTORY_SEPARATOR.'regional.log',
                        'locking' => true, 'permission' => 0600, 'tap' => [RegionalLog::class]],
                    'emergency' => ['path' => $paths['logs'].DIRECTORY_SEPARATOR.'emergency.log'],
                ],
            ],
        ]);
    }

    public function path(string $slot): string
    {
        Deployment::require(isset($this->paths[$slot]));

        return $this->paths[$slot];
    }

    /** 仅公开展示投影允许跨请求缓存。私价、客户资料、地址、订单、附件和会话不得传入。 */
    public function publicKey(object $market, string $locale, ?object $area, string $revision, string $filter): string
    {
        Deployment::require(in_array($locale, ['zh', 'en', 'ja'], true) && $revision !== ''
            && $market->status === 'published'
            && ($area === null || (int) $area->market_id === (int) $market->id));

        return $this->namespace.':public:'.hash('sha256', json_encode([
            $market->code, $market->channel_id, $market->currency, $market->policy_rev, $locale,
            $area?->ref, $area?->mode, $revision, $filter,
        ], JSON_THROW_ON_ERROR));
    }
}
