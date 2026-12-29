<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Models\PaymentTransaction;
use ZipArchive;

final class SkillPurchase
{
    public static function create(int $customer, int $product): array
    {
        $id = DB::table('orders')->insertGetId(['customer_id' => $customer, 'increment_id' => testUniqueNo('P2'),
            'order_type' => 'skill', 'status' => 'processing', 'grand_total' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $line = DB::table('order_items')->insertGetId(['order_id' => $id, 'product_id' => $product,
            'type' => 'simple', 'name' => 'QA purchase', 'sku' => uniqid(), 'qty_ordered' => 1, 'price' => 100, 'total' => 100]);
        self::receipt($id);

        return ['order_id' => $id, 'order_item_id' => $line];
    }

    public static function receipt(int $id): void
    {
        if (DB::connection()->getDatabaseName() !== 'summon_mecha_step10_test') {
            throw new \LogicException('Test store required');
        }
        PaymentTransaction::create(['order_id' => $id, 'out_trade_no' => testUniqueNo('PAY'),
            'transaction_id' => testUniqueNo('TX'), 'gateway' => 'wechat',
            'amount' => DB::table('orders')->where('id', $id)->value('grand_total'),
            'status' => 'paid', 'paid_at' => now()]);
    }

    public static function trialPackage(int $productId): void
    {
        config(['skill_delivery.asset_disk' => 'p2_trial']);
        $disk = \Illuminate\Support\Facades\Storage::fake('p2_trial');
        $file = "trial-$productId.skill";
        $zip = new ZipArchive();
        $zip->open($disk->path($file), ZipArchive::CREATE);
        $zip->addFromString('manifest.json', json_encode(['version' => '1.0.0', 'entrypoint' => 'qa.txt']));
        $zip->addFromString('qa.txt', 'QA simulation only');
        $zip->close();
        \Webkul\Shop\Models\SkillAsset::create(['skill_version_id' => DB::table('skill_versions')->where('product_id', $productId)->value('id'),
            'carrier_type' => 'file', 'file_path' => $file, 'file_name' => $file, 'file_size' => $disk->size($file),
            'file_hash' => hash_file('sha256', $disk->path($file))]);
    }
}
