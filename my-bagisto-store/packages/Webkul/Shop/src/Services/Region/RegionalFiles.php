<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** 私有下载必须同时满足本区、本主机、本市场、主体、当前版本和调用方提供的实时业务授权。 */
final readonly class RegionalFiles
{
    public function __construct(
        private RegionalResources $resources,
        private RegionRuntime $runtime,
        private MarketDirectory $directory,
    ) {}

    private function scope(string $market, string $ref, string $purpose, int $version, Closure $authorize): array
    {
        $principal = $this->runtime->principal();
        $entry = $this->directory->find($market);
        if (! $principal || ! $entry || ! Str::isUuid($ref) || $version < 1
            || ! in_array($purpose, ['attachment', 'export', 'license', 'evidence'], true)
            || $authorize($entry, $principal, $ref, $purpose, $version) !== true) {
            throw new NotFoundHttpException;
        }

        return [$this->resources->namespace, $this->resources->downloadHost, $market,
            $entry->ref, $principal, $ref, $purpose, $version];
    }

    private function objectKey(array $scope): string
    {
        // 主机和主体限制本次读取，资源归属由市场、对象、用途和版本决定。
        return 'private/'.hash('sha256', json_encode([
            $scope[0], $scope[3], $scope[5], $scope[6], $scope[7],
        ], JSON_THROW_ON_ERROR));
    }

    public function put(string $market, string $ref, string $purpose, int $version, string $bytes, Closure $authorize): void
    {
        $scope = $this->scope($market, $ref, $purpose, $version, $authorize);
        $key = $this->objectKey($scope);
        $disk = Storage::disk($purpose === 'export' ? 'exports' : 'files');
        $lock = app('cache')->lock('private:'.$key, 60);
        $lock->block(3, static function () use ($disk, $key, $bytes): void {
            if ($disk->exists($key)) {
                throw new \LogicException('OBJECT_VERSION_EXISTS');
            }
            $disk->put($key, Crypt::encryptString($bytes), ['visibility' => 'private']);
        });
    }

    public function issue(string $market, string $ref, string $purpose, int $version, Closure $authorize): string
    {
        $scope = $this->scope($market, $ref, $purpose, $version, $authorize);

        return Crypt::encryptString(json_encode([$scope, time() + 60], JSON_THROW_ON_ERROR));
    }

    public function download(string $host, string $ticket, string $market, string $ref, string $purpose,
        int $version, Closure $authorize): string
    {
        if ($host !== $this->resources->downloadHost || strlen($ticket) > 4096) {
            throw new NotFoundHttpException;
        }
        try {
            $data = json_decode(Crypt::decryptString($ticket), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            throw new NotFoundHttpException;
        }
        $scope = $this->scope($market, $ref, $purpose, $version, $authorize);
        if (($data[0] ?? null) !== $scope || ! is_int($data[1] ?? null) || $data[1] <= time()) {
            throw new NotFoundHttpException;
        }
        $disk = Storage::disk($purpose === 'export' ? 'exports' : 'files');
        $key = $this->objectKey($scope);
        if (! $disk->exists($key)) {
            throw new NotFoundHttpException;
        }

        return Crypt::decryptString($disk->get($key));
    }
}
