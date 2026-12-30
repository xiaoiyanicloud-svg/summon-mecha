<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalResources;

/** 文件名只从规范化标识推导。收件区和正式副本均位于当前进程的私有槽位。 */
final class CatalogAssetFiles
{
    private static function checked(string $path, array $technical)
    {
        clearstatcache(true, $path);
        Guard::check(! is_link($path) && realpath($path) === $path && is_file($path), 404, 'ASSET_MISSING');
        $handle = fopen($path, 'rb');
        try {
            Guard::check($handle && flock($handle, LOCK_SH | LOCK_NB), 409, 'ASSET_BUSY');
            $facts = fstat($handle);
            $limit = filter_var(getenv('PC_CATALOG_ASSET_MAX_BYTES', true), FILTER_VALIDATE_INT);
            Guard::check($limit > 0 && $facts && $facts['nlink'] === 1 && $facts['size'] > 0
                && $facts['size'] <= $limit, 422, 'ASSET_SIZE');
            $hash = hash_init('sha256');
            Guard::check(hash_update_stream($hash, $handle) === $facts['size']
                && hash_equals($technical['content_sha256'], hash_final($hash)), 409, 'ASSET_DIGEST');
            if ($technical['role'] === 'public_media') {
                rewind($handle);
                $head = fread($handle, 262144);
                $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
                Guard::check($type === $technical['mime'], 422, 'ASSET_FORMAT');
                if ($type !== 'video/mp4') {
                    $image = @getimagesizefromstring($head);
                    Guard::check($image && $image[0] > 0 && $image[1] > 0 && $image['mime'] === $type,
                        422, 'ASSET_FORMAT');
                } else {
                    Guard::check(substr($head, 4, 4) === 'ftyp', 422, 'ASSET_FORMAT');
                }
            }
            Guard::check(rewind($handle));

            return $handle;
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw $e;
        }
    }

    /** 返回已校验且持有读锁的同一文件句柄，调用方必须关闭。 */
    public static function openPackage(array $body, string $market)
    {
        Guard::check($body['kind'] === 'skill' && $body['technical']['role'] === 'finished_package');
        $key = hash('sha256', $market.'|'.MasterPayload::digest($body));
        $file = app(RegionalResources::class)->path('files').DIRECTORY_SEPARATOR.'catalog-object-'.$key;

        return self::checked($file, $body['technical']);
    }

    /** 只在审核接收时建立不可覆盖副本。重试可复核已写完、尚未登记的相同对象。 */
    public static function inspect(array $body, string $market, bool $receive): int
    {
        $tech = $body['technical'];
        $root = app(RegionalResources::class)->path('files').DIRECTORY_SEPARATOR;
        $key = hash('sha256', $market.'|'.MasterPayload::digest($body));
        $target = $root.'catalog-object-'.$key;
        if ($receive && ! file_exists($target)) {
            Guard::check(MasterPayload::uuid($tech['asset_ref']) && ! is_link($target));
            $input = self::checked($root.'catalog-in-'.$tech['asset_ref'], $tech);
            $output = null;
            try {
                $output = fopen($target, 'xb');
                Guard::check($output && flock($output, LOCK_EX | LOCK_NB), 409, 'ASSET_BUSY');
                Guard::check(stream_copy_to_stream($input, $output) === fstat($input)['size'] && fflush($output),
                    503, 'ASSET_STORAGE');
            } finally {
                if (is_resource($output)) {
                    fclose($output);
                }
                fclose($input);
            }
        }
        $verified = self::checked($target, $tech);
        try {
            return fstat($verified)['size'];
        } finally {
            fclose($verified);
        }
    }
}
