<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Facades\DB;
use Webkul\Installer\Database\Seeders;

/** 只接受已完成原迁移、尚未建立任何业务或渠道的全新本区库。升级路径不得调用。 */
final class RegionalDictionary
{
    public static function assertEmpty(): void
    {
        // 旧迁移 2023_09_20_102635 在全新库写入此唯一内置项。原安装器随后按固定映射把它设为 ID 28。
        Deployment::require(DB::table('attributes')->count() === 1 && DB::table('attributes')->where([
            'code' => 'manage_stock', 'admin_name' => 'Manage Stock', 'type' => 'boolean',
            'is_user_defined' => 0, 'value_per_channel' => 1, 'default_value' => '1', 'position' => 1,
        ])->exists());
        foreach ([
            'admins', 'roles', 'attribute_families', 'attribute_groups', 'attribute_group_mappings',
            'attribute_translations', 'attribute_options', 'attribute_option_translations',
            'categories', 'category_translations', 'channels', 'channel_translations', 'channel_currencies',
            'channel_locales', 'channel_inventory_sources', 'locales', 'currencies', 'customer_groups',
            'countries', 'country_states', 'core_config', 'inventory_sources', 'customers',
            'products', 'orders', 'addresses', 'invoices', 'shipments', 'refunds',
        ] as $table) {
            Deployment::require(! DB::table($table)->exists());
        }
    }

    public static function install(array $settings): void
    {
        self::assertEmpty();
        $locales = $settings['locales'] ?? [];
        $currencies = $settings['currencies'] ?? [];
        Deployment::require(is_array($locales) && array_is_list($locales) && count($locales) > 0
            && ! array_diff($locales, ['zh_CN', 'en', 'ja']) && count($locales) === count(array_unique($locales))
            && is_array($currencies) && array_is_list($currencies) && count($currencies) > 0
            && count($currencies) === count(array_unique($currencies)));
        foreach ($currencies as $currency) {
            Deployment::require(is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency));
        }
        $params = [
            'allowed_locales' => $locales, 'default_locale' => $locales[0],
            'allowed_currencies' => $currencies, 'default_currency' => $currencies[0],
        ];
        // 只复用框架字典。原 ChannelTableSeeder 会写固定库存源关系，改为显式建立无供应能力的渠道。
        foreach ([
            Seeders\Attribute\DatabaseSeeder::class, Seeders\Category\DatabaseSeeder::class,
            Seeders\Core\LocalesTableSeeder::class, Seeders\Core\CurrencyTableSeeder::class,
            Seeders\Core\CountriesTableSeeder::class, Seeders\Core\StatesTableSeeder::class,
            Seeders\Customer\CustomerGroupTableSeeder::class, Seeders\User\RolesTableSeeder::class,
        ] as $class) {
            (new $class)->setContainer(app())->run($params);
        }
        $category = DB::table('categories')->whereNull('parent_id')->sole();
        $locale = DB::table('locales')->where('code', $locales[0])->sole();
        $currency = DB::table('currencies')->where('code', $currencies[0])->sole();
        $channel = DB::table('channels')->insertGetId([
            'code' => 'default', 'theme' => 'default', 'hostname' => config('app.url'),
            'root_category_id' => $category->id, 'default_locale_id' => $locale->id,
            'base_currency_id' => $currency->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (DB::table('locales')->get() as $row) {
            DB::table('channel_locales')->insert(['channel_id' => $channel, 'locale_id' => $row->id]);
            DB::table('channel_translations')->insert([
                'channel_id' => $channel, 'locale' => $row->code, 'home_seo' => '{}',
                'name' => trans('installer::app.seeders.core.channels.name', [], $row->code),
            ]);
        }
        foreach (DB::table('currencies')->get() as $row) {
            DB::table('channel_currencies')->insert(['channel_id' => $channel, 'currency_id' => $row->id]);
        }
        Deployment::require(! DB::table('admins')->exists() && ! DB::table('inventory_sources')->exists()
            && ! DB::table('products')->exists() && ! DB::table('customers')->exists());
    }
}
