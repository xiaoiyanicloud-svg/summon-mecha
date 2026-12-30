<?php

declare(strict_types=1);

use Webkul\Shop\Services\Catalog\MasterPayload as Payload;
use Webkul\Shop\Services\Region\RegionalFailure;

$base = __DIR__.'/../../packages/Webkul/Shop/src/Services/';
require $base.'Region/RegionalFailure.php';
require $base.'Catalog/MasterPayload.php';

$uuid = '39df2819-51a9-4239-9f06-ac8c712d24bf';
$metadata = ['asset_ref' => $uuid, 'license_ref' => $uuid, 'content_sha256' => hash('sha256', 'synthetic')];
$examples = [
    'brand' => ['brand_code' => 'digital'],
    'category' => ['category_code' => 'wheels'],
    'model' => ['model_code' => 'X1', 'brand_ref' => $uuid, 'category_ref' => $uuid],
    'spec' => ['model_ref' => $uuid, 'measurements' => ['reach_mm' => 30, 'weight_g' => 500]],
    'media' => $metadata + ['role' => 'public_media', 'mime' => 'image/jpeg'],
    'skill' => $metadata + ['role' => 'finished_package', 'model_ref' => $uuid, 'skill_version' => '1.1',
        'channel' => 'stable', 'license_mode' => 'per_device', 'compatibility_sha256' => hash('sha256', 'qa')],
];
$denied = [];
function refuse(string $test, array $data): void
{
    global $denied;
    try {
        Payload::normalize($data);
    } catch (RegionalFailure $e) {
        if ($e->status === 422 && $e->reason === 'VALIDATION_FAILED') {
            $denied[] = $test;
            return;
        }
    }
    throw new RuntimeException($test);
}
foreach ($examples as $kind => $object) {
    $item = ['schema' => 1, 'master_uuid' => $uuid, 'version' => 1, 'kind' => $kind, 'technical' => $object,
        'scope' => ['INTL' => ['display'], 'CN' => ['delivery', 'sale']], 'titles' => ['zh' => '合成一号', 'en' => 'QA X'],
        'valid_until' => '2027-03-02T00:00:00Z'];
    $ok = Payload::normalize($item);
    $reverse = array_reverse($item, true);
    $reverse['technical'] = array_reverse($object, true);
    $reverse['scope']['CN'] = ['sale', 'delivery'];
    $time = '2027-03-01T00:00:00Z';
    if (Payload::digest($ok) !== Payload::digest(Payload::normalize($reverse))
        || Payload::missing($ok) !== ['ja'] || Payload::permits($ok, 'INTL', 'delivery', $time)
        || ! Payload::permits($ok, 'INTL', 'display', $time) || Payload::permits($ok, 'CN', 'display', $time)
        || ! Payload::permits($ok, 'CN', 'sale', $time) || ! Payload::permits($ok, 'CN', 'delivery', $time)
        || Payload::permits($ok, 'CN', 'sale', $item['valid_until']) || Payload::permits($ok, 'XX', 'sale', $time)) {
        throw new RuntimeException('scope or digest');
    }
    foreach (['price', 'cost', 'inventory', 'sales_count', 'customer', 'supplier', 'email', 'file_name', 'file_path',
        'file_size', 'entrypoint', 'payload', 'private_note', 'license_id', 'device_ref', 'sku', 'sourceSkuId'] as $field) {
        refuse($kind.'.'.$field, array_replace($item, ['technical' => $object + [$field => 'private']]));
    }
}
foreach ([['kind', 'robot'], ['scope', []], ['scope', ['INTL' => ['display', 'display']]],
    ['scope', ['CN' => ['download']]], ['scope', ['unknown' => ['sale']]], ['valid_until', '2027-02-29T00:00:00Z'],
    ['titles', ['zh' => '发现<script>']], ['titles', ['ja' => 'QA@example.invalid']], ['titles', ['en' => 'X../secret']],
    ['version', 1.5], ['schema', 2], ['inventory', 1]] as [$key, $value]) {
    refuse($key, array_replace($item, [$key => $value]));
}
foreach (['channel' => 'private', 'role' => 'source', 'license_mode' => 'unlimited', 'content_sha256' => '1234'] as $field => $wrong) {
    refuse($field, array_replace($item, ['technical' => array_replace($examples['skill'], [$field => $wrong])]));
}
refuse('spec.selling_price', array_replace($item, ['kind' => 'spec', 'technical' => ['model_ref' => $uuid,
    'measurements' => ['selling_price' => 2]]]));
echo json_encode(['kinds' => array_keys($examples), 'negative' => count($denied), 'forbidden' => $denied], JSON_THROW_ON_ERROR).PHP_EOL;
