<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 共享协议只接收逐项提名的技术字段，禁止从业务模型整行序列化。 */
final class MasterPayload
{
    public const KINDS = ['brand', 'category', 'model', 'spec', 'media', 'skill'];
    public const LOCALES = ['zh', 'en', 'ja'];
    public const USES = ['display', 'sale', 'delivery'];

    private const FIELDS = [
        'brand' => ['brand_code'],
        'category' => ['category_code'],
        'model' => ['model_code', 'brand_ref', 'category_ref'],
        'spec' => ['model_ref', 'measurements'],
        'media' => ['asset_ref', 'role', 'mime', 'content_sha256', 'license_ref'],
        'skill' => ['model_ref', 'skill_version', 'channel', 'license_mode', 'compatibility_sha256',
            'asset_ref', 'role', 'content_sha256', 'license_ref'],
    ];

    public static function uuid(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value);
    }

    public static function valid(bool $condition): void
    {
        Guard::check($condition, 422, 'VALIDATION_FAILED');
    }

    public static function fields(mixed $object, array $names): void
    {
        self::valid(is_array($object) && count($object) === count($names) && ! array_diff($names, array_keys($object)));
    }

    public static function scope(mixed $scope): array
    {
        self::valid(is_array($scope) && $scope && ! array_diff(array_keys($scope), ['CN', 'INTL']));
        foreach ($scope as $region => $uses) {
            self::valid(is_array($uses) && array_is_list($uses) && $uses !== []);
            foreach ($uses as $use) {
                self::valid(in_array($use, self::USES, true));
            }
            $ordered = array_values(array_intersect(self::USES, $uses));
            self::valid(count($ordered) === count($uses));
            $scope[$region] = $ordered;
        }
        ksort($scope);

        return $scope;
    }

    public static function technical(string $kind, mixed $attributes): array
    {
        self::valid(isset(self::FIELDS[$kind]));
        self::fields($attributes, self::FIELDS[$kind]);
        foreach ($attributes as $key => $value) {
            if ($key === 'measurements') {
                $units = ['height_mm', 'width_mm', 'depth_mm', 'weight_g', 'reach_mm',
                    'payload_g', 'battery_wh', 'runtime_min', 'speed_mm_s', 'degrees_of_freedom'];
                self::valid(is_array($value) && $value && ! array_diff(array_keys($value), $units));
                foreach ($value as $quantity) {
                    self::valid(is_int($quantity) && $quantity >= 0 && $quantity < 1000000000);
                }
                continue;
            }
            self::valid(is_string($value));
            self::valid(match (true) {
                str_ends_with($key, '_code') => (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $value),
                str_ends_with($key, '_ref') => self::uuid($value),
                str_ends_with($key, '_sha256') => (bool) preg_match('/^[0-9a-f]{64}$/D', $value),
                $key === 'skill_version' => (bool) preg_match('/^[0-9][a-zA-Z0-9._-]{0,31}$/D', $value),
                $key === 'channel' => in_array($value, ['stable', 'beta'], true),
                $key === 'license_mode' => $value === 'per_device',
                $key === 'role' => $value === ($kind === 'media' ? 'public_media' : 'finished_package'),
                $key === 'mime' => in_array($value, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4'], true),
                default => false,
            });
        }

        return self::canonical($attributes);
    }

    public static function normalize(array $input): array
    {
        self::fields($input, ['schema', 'master_uuid', 'kind', 'version', 'titles', 'technical', 'scope', 'valid_until']);
        self::valid($input['schema'] === 1 && self::uuid($input['master_uuid']) && in_array($input['kind'], self::KINDS, true)
            && is_int($input['version']) && $input['version'] > 0 && is_array($input['titles']) && $input['titles']
            && ! array_diff(array_keys($input['titles']), self::LOCALES));
        foreach ($input['titles'] as $title) {
            // 仅短标题。无 HTML、地址、长数字标识、路径或自由备注字段。
            self::valid(is_string($title) && trim($title) === $title
                && preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N} ()（）.·・_+\x{2013}-]{0,119}$/uD', $title)
                && ! preg_match('/\p{N}{7,}|\.{2}/u', $title));
        }
        $expiry = $input['valid_until'];
        self::valid(is_string($expiry) && (bool) preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $expiry));
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $expiry, new DateTimeZone('UTC'));
        self::valid($time && $time->format('Y-m-d\TH:i:s\Z') === $expiry);
        $input['technical'] = self::technical($input['kind'], $input['technical']);
        $input['scope'] = self::scope($input['scope']);

        return self::canonical($input);
    }

    public static function missing(array $approved): array
    {
        return array_values(array_diff(self::LOCALES, array_keys($approved['titles'])));
    }

    public static function permits(array $payload, string $region, string $use, string $utc): bool
    {
        return in_array($region, ['CN', 'INTL'], true) && in_array($use, self::USES, true)
            && $payload['valid_until'] > $utc && in_array($use, $payload['scope'][$region] ?? [], true);
    }

    private static function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $name => $value) {
            if (is_array($value)) {
                $data[$name] = self::canonical($value);
            }
        }

        return $data;
    }

    public static function encode(array $data): string
    {
        return json_encode(self::canonical($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function digest(array $data): string
    {
        return hash('sha256', self::encode($data));
    }
}
