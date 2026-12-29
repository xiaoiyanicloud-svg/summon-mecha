<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

/** 单机区域进程池。先取得名额再启动框架及 PDO。旧入口不经过这里。 */
final class RegionAdmission
{
    private function __construct(private mixed $handle) {}

    public static function acquire(Deployment $pin, bool $probe): ?self
    {
        $budget = $pin->httpBudget();
        $data = $pin->resources();
        $root = $data['root'];
        $dir = $root.DIRECTORY_SEPARATOR.'locks';
        $marker = $dir.DIRECTORY_SEPARATOR.'.region-pin';
        $scope = 'pc.'.$pin->value('environment').'.'.strtolower($pin->value('region'));
        Deployment::require($root === getenv('PC_RESOURCE_ROOT', true) && basename($root) === $scope
            && realpath($root) === $root && realpath($dir) === $dir && realpath($marker) === $marker
            && ! is_link($dir) && ! is_link($marker) && is_file($marker) && filesize($marker) <= 512
            && hash_file('sha256', $marker) === ($data['bindings']['locks'] ?? null)
            && str_starts_with(file_get_contents($marker), $scope."\n".$pin->value('uuid')."\nlocks\n"));
        $prefix = $dir.DIRECTORY_SEPARATOR.($probe ? 'ops' : 'http');
        $slots = $probe ? 1 : $budget['slots'];
        for ($i = 0; $i < $slots; $i++) {
            $handle = self::open($prefix.'-'.$i.'.slot');
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $permit = new self($handle);
                if (! $probe && ! self::allowRequest($prefix.'.window', $budget['per_minute'])) {
                    $permit->release();

                    return null;
                }

                return $permit;
            }
            fclose($handle);
        }

        return null;
    }

    private static function open(string $path): mixed
    {
        Deployment::require(! is_link($path) && (! file_exists($path) || (realpath($path) === $path && is_file($path))));
        $file = fopen($path, 'c+b');
        Deployment::require(is_resource($file) && realpath($path) === $path && fstat($file)['nlink'] === 1);

        return $file;
    }

    private static function allowRequest(string $path, int $limit): bool
    {
        $file = self::open($path);
        try {
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $window = intdiv(time(), 60);
            $raw = stream_get_contents($file, 64);
            Deployment::require($raw === '' || preg_match('/^[0-9]{1,12} [0-9]{1,9}$/D', $raw));
            [$start, $used] = $raw === '' ? [0, 0] : array_map('intval', explode(' ', $raw));
            $current = $start === $window ? $used : 0;
            if ($current >= $limit) {
                return false;
            }
            $next = $window.' '.($current + 1);
            Deployment::require(rewind($file) && ftruncate($file, 0)
                && fwrite($file, $next) === strlen($next) && fflush($file));

            return true;
        } finally {
            fclose($file);
        }
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
