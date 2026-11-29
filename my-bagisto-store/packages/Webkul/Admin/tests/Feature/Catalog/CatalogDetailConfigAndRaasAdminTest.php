<?php

use Illuminate\Support\Facades\DB;
use Webkul\Core\Models\CoreConfig;
use Webkul\Product\Models\Product;
use Webkul\Shop\Models\DeviceModel;
use Webkul\Shop\Models\MerchantProductExt;
use Webkul\Shop\Models\MerchantRentalPlan;
use Webkul\Shop\Services\Catalog\CatalogDetailConfigService;
use Webkul\User\Models\Admin as AdminModel;
use Webkul\User\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

function createTestRaasProduct(array $overrides = []): Product
{
    $familyId = (int) DB::table('attribute_families')->orderBy('id')->value('id') ?: 1;
    $sku = $overrides['sku'] ?? ('RAAS-ADM-'.strtoupper(uniqid()));

    $product = Product::query()->create([
        'type'                => 'simple',
        'attribute_family_id' => $familyId,
        'sku'                 => $sku,
    ]);

    if (DB::getSchemaBuilder()->hasTable('product_flat')) {
        $channelCode = core()->getDefaultChannelCode() ?: 'default';
        $localeCode = app()->getLocale() ?: 'zh_CN';
        DB::table('product_flat')->insert([
            'product_id'           => $product->id,
            'sku'                  => $sku,
            'type'                 => 'simple',
            'name'                 => $overrides['name'] ?? '总后台RaaS联调测试机器人',
            'short_description'    => '测试简述',
            'description'          => '<p>测试富文本详情</p>',
            'url_key'              => strtolower($sku),
            'price'                => $overrides['price'] ?? 1999.00,
            'status'               => 1,
            'visible_individually' => 1,
            'channel'              => $channelCode,
            'locale'               => $localeCode,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    return $product;
}

function createLimitedAdminWithoutCatalogEdit(): AdminModel
{
    $role = Role::query()->create([
        'name'            => '受限只读测试角色-'.uniqid(),
        'description'     => 'No catalog edit permission',
        'permission_type' => 'custom',
        'permissions'     => ['dashboard'],
    ]);

    return AdminModel::factory()->create(['role_id' => $role->id, 'status' => 1]);
}

afterEach(function () {
    CoreConfig::query()
        ->where('code', CatalogDetailConfigService::GLOBAL_CONFIG_CODE)
        ->orWhere('code', 'like', CatalogDetailConfigService::PRODUCT_OVERRIDE_PREFIX.'%')
        ->delete();
});

it('总后台详情保障与FAQ配置页可渲染，修改后公开接口与聚合接口实时同步并支持重置', function () {
    $this->loginAsAdmin();

    get(route('admin.catalog.detail-config.edit'))
        ->assertOk()
        ->assertSeeText('商品详情保障横幅、服务条款与 FAQ 配置')
        ->assertSeeText('租售・平台保障');

    post(route('admin.catalog.detail-config.update'), [
        'guarantee_banner_enabled' => '1',
        'guarantee_banner_url'     => 'https://cdn.example.com/banners/custom-insure.webp',
        'guarantee_scope_note'     => '后台动态配置的保障范围底注',
        'official_accessory_title' => '召唤自营・严选配件保障',
        'service_configs'          => [
            'rent' => [
                'title' => '企业租赁・专属护航',
                'items' => [
                    ['label' => '极速交付', 'value' => '48小时内工程师送机进场调试'],
                    ['label' => '备用机', 'value' => '故障4小时响应替换'],
                ],
            ],
            'buy' => [
                'title' => '整机直采・原厂联保',
                'items' => [
                    ['label' => '质保', 'value' => '整机12个月原厂质保'],
                ],
            ],
            'accessory' => [
                'title' => '配件直发・品质保障',
                'items' => [
                    ['label' => '发货', 'value' => '顺丰包邮次日达'],
                ],
            ],
        ],
        'faq_present' => '1',
        'faq_list'    => [
            ['q' => '支持跨省巡展租赁吗？', 'a' => '全国一二线城市均支持跨城调度。'],
            ['q' => '空问题应被自动过滤', 'a' => '   '],
        ],
    ])->assertRedirect(route('admin.catalog.detail-config.edit'));

    // 1) 独立只读接口实时生效且过滤空白问答
    $detailApi = getJson(route('shop.api.catalog.detail-config'))
        ->assertOk()
        ->json('data');

    expect($detailApi['guarantee_banner_enabled'])->toBeTrue()
        ->and($detailApi['guarantee_banner_url'])->toBe('https://cdn.example.com/banners/custom-insure.webp')
        ->and($detailApi['guarantee_scope_note'])->toBe('后台动态配置的保障范围底注')
        ->and($detailApi['official_accessory_title'])->toBe('召唤自营・严选配件保障')
        ->and($detailApi['service_configs']['rent']['title'])->toBe('企业租赁・专属护航')
        ->and($detailApi['service_configs']['rent']['items'])->toHaveCount(2)
        ->and($detailApi['faq_list'])->toHaveCount(1)
        ->and($detailApi['faq_list'][0]['q'])->toBe('支持跨省巡展租赁吗？');

    // 2) /api/brands 与 /api/tob-catalog 同步携带同一份 detail_config
    $brandsMeta = getJson(route('shop.api.brands.index'))->assertOk()->json('data.detail_config');
    expect($brandsMeta['service_configs']['rent']['title'])->toBe('企业租赁・专属护航');

    $tobMeta = getJson(route('shop.api.tob-catalog.index'))->assertOk()->json('data.detail_config');
    expect($tobMeta['faq_list'][0]['q'])->toBe('支持跨省巡展租赁吗？');

    // 3) 恶意协议 javascript: URL 自动拦截并回退默认静态路径，清空 FAQ 保持空数组
    postJson(route('admin.catalog.detail-config.update'), [
        'guarantee_banner_enabled' => false,
        'guarantee_banner_url'     => 'javascript:alert(1)',
        'faq_present'              => true,
    ])->assertOk();

    $afterClear = getJson(route('shop.api.catalog.detail-config'))->assertOk()->json('data');
    expect($afterClear['guarantee_banner_enabled'])->toBeFalse()
        ->and($afterClear['guarantee_banner_url'])->toBe('/static/baoxian.webp')
        ->and($afterClear['faq_list'])->toBe([]);

    // 4) 一键重置恢复默认 4 条 FAQ
    post(route('admin.catalog.detail-config.reset'))
        ->assertRedirect(route('admin.catalog.detail-config.edit'));

    $resetData = getJson(route('shop.api.catalog.detail-config'))->assertOk()->json('data');
    expect($resetData['guarantee_banner_enabled'])->toBeTrue()
        ->and($resetData['faq_list'])->toHaveCount(4);
});

it('总后台商品编辑可维护 RaaS 扩展、阶梯租期方案与单品详情覆盖，并实时反映到买家端商品接口', function () {
    $this->loginAsAdmin();

    $dmCode = 'raas_adm_dm_'.uniqid();
    $dm = DeviceModel::query()->create([
        'model_code'         => $dmCode,
        'model_name'         => '宇树 G1 旗舰测试版',
        'brand'              => 'unitree',
        'degrees_of_freedom' => 23,
        'comm_channels'      => ['agent', 'manual'],
        'status'             => DeviceModel::STATUS_ACTIVE,
        'sort_order'         => 10,
    ]);

    $product = createTestRaasProduct(['name' => '宇树 G1 商用巡展租赁版', 'price' => 1680]);

    try {
        // 1) 商品编辑页渲染出 RaaS 扩展面板
        get(route('admin.catalog.products.edit', $product->id))
            ->assertOk()
            ->assertSee('RaaS 租售扩展、技术参数与阶梯方案', false);

        // 2) 保存 RaaS 扩展档案 + 单商品详情覆盖
        postJson(route('admin.catalog.products.raas.profile.update', $product->id), [
            'product_type'      => MerchantProductExt::TYPE_RENTAL_ROBOT,
            'fulfillment_type'  => 'rental',
            'shelf_status'      => 'on_shelf',
            'price_yuan'        => 89900,
            'daily_rent_yuan'   => 1580.50,
            'deposit_yuan'      => 15000,
            'min_rent_days'     => 3,
            'rentable_stock'    => 6,
            'sellable_stock'    => 2,
            'compatible_models' => [$dmCode],
            'param_specs'       => [
                ['name' => '自由度/关节', 'value' => '23 DoF'],
                ['name' => '续航时间', 'value' => '3.5 小时'],
                ['name' => '额定负载', 'value' => '4.0 kg'],
            ],
            'detail_override'   => [
                'banner_mode'          => 'custom',
                'guarantee_banner_url' => '/storage/banners/g1-vip.webp',
                'guarantee_scope_note' => '本机型含工程师驻场护航险',
                'service_title'        => '旗舰机型・驻场全保',
                'service_items'        => [
                    ['label' => '驻场', 'value' => '认证工程师全程跟场支持'],
                ],
                'faq_list'             => [
                    ['q' => '本机型是否需要三相电？', 'a' => '标配便携充电器，普通 220V 市电即可补能。'],
                ],
            ],
        ])->assertOk();

        // 验证数据库存储为关联字典格式（兼容商家后台表单读取）
        $ext = MerchantProductExt::query()->where('product_id', $product->id)->firstOrFail();
        expect($ext->daily_rent_cents)->toBe(158050)
            ->and($ext->deposit_cents)->toBe(1500000)
            ->and($ext->min_rent_days)->toBe(3)
            ->and($ext->rentable_stock)->toBe(6)
            ->and($ext->param_specs)->toBe([
                '自由度/关节' => '23 DoF',
                '续航时间'   => '3.5 小时',
                '额定负载'   => '4.0 kg',
            ]);

        // 3) 校验非法租期范围（max_days < min_days）返回 422
        postJson(route('admin.catalog.products.raas.plans.store', $product->id), [
            'name'            => '非法租期测试',
            'period_unit'     => 'day',
            'min_days'        => 10,
            'max_days'        => 5,
            'base_price_yuan' => 1200,
        ])->assertStatus(422);

        // 4) 新增两条阶梯方案（一条周租启用、一条季租稍后停用）
        $plan1Id = postJson(route('admin.catalog.products.raas.plans.store', $product->id), [
            'name'            => '巡展周租优享计划',
            'period_unit'     => 'week',
            'min_days'        => 5,
            'max_days'        => 30,
            'base_price_yuan' => 1380,
            'deposit_yuan'    => 12000,
            'enabled'         => true,
        ])->assertOk()->json('data.id');

        $plan2Id = postJson(route('admin.catalog.products.raas.plans.store', $product->id), [
            'name'            => '高校科研季租计划',
            'period_unit'     => 'quarter',
            'min_days'        => 90,
            'max_days'        => 180,
            'base_price_yuan' => 980,
            'enabled'         => true,
        ])->assertOk()->json('data.id');

        // 停用第二条方案，确认公开接口只暴露启用中的方案
        postJson(route('admin.catalog.products.raas.plans.toggle', [$product->id, $plan2Id]))
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        // 5) 买家端 GET /api/products/{id} 实时输出完整 raas_meta 与单品 detail_override
        $raasMeta = getJson(route('shop.api.products.show', $product->id))
            ->assertOk()
            ->json('data.raas_meta');

        expect($raasMeta['daily_rent_yuan'])->toBe('1580.50')
            ->and($raasMeta['deposit_yuan'])->toBe('15000.00')
            ->and($raasMeta['min_rent_days'])->toBe(5) // 与启用方案 min_days(5) 自动对齐取严
            ->and($raasMeta['max_rent_days'])->toBe(30)
            ->and($raasMeta['rentable_stock'])->toBe(6)
            ->and($raasMeta['compatible_model_names'])->toContain('宇树 G1 旗舰测试版')
            ->and($raasMeta['rental_plans'])->toHaveCount(1)
            ->and($raasMeta['rental_plans'][0]['name'])->toBe('巡展周租优享计划')
            ->and($raasMeta['detail_override']['service_title'])->toBe('旗舰机型・驻场全保')
            ->and($raasMeta['detail_override']['faq_list'][0]['q'])->toBe('本机型是否需要三相电？');

        // 6) 将单品覆盖改回 inherit 空值时自动清理 core_config 覆盖记录
        postJson(route('admin.catalog.products.raas.profile.update', $product->id), [
            'product_type'     => MerchantProductExt::TYPE_RENTAL_ROBOT,
            'fulfillment_type' => 'rental',
            'min_rent_days'    => 3,
            'rentable_stock'   => 6,
            'sellable_stock'   => 2,
            'detail_override'  => [
                'banner_mode' => 'inherit',
            ],
        ])->assertOk()->assertJsonPath('data.detail_override', null);

        expect(
            CoreConfig::query()->where('code', CatalogDetailConfigService::productConfigCode($product->id))->exists()
        )->toBeFalse();

        // 7) 删除阶梯方案
        deleteJson(route('admin.catalog.products.raas.plans.delete', [$product->id, $plan1Id]))->assertOk();
        deleteJson(route('admin.catalog.products.raas.plans.delete', [$product->id, $plan2Id]))->assertOk();
        expect(MerchantRentalPlan::query()->where('product_id', $product->id)->count())->toBe(0);
    } finally {
        MerchantRentalPlan::query()->where('product_id', $product->id)->delete();
        MerchantProductExt::query()->where('product_id', $product->id)->delete();
        DB::table('product_flat')->where('product_id', $product->id)->delete();
        $product->delete();
        $dm->delete();
    }
});

it('无目录编辑权限的后台账号无法修改详情全局配置或商品 RaaS 扩展', function () {
    $limitedAdmin = createLimitedAdminWithoutCatalogEdit();
    $product = createTestRaasProduct();

    try {
        actingAs($limitedAdmin, 'admin');

        postJson(route('admin.catalog.detail-config.update'), [
            'guarantee_scope_note' => '越权写入',
        ])->assertStatus(403);

        postJson(route('admin.catalog.products.raas.profile.update', $product->id), [
            'product_type'     => MerchantProductExt::TYPE_SALE_ROBOT,
            'fulfillment_type' => 'sale',
            'min_rent_days'    => 1,
            'sellable_stock'   => 1,
            'rentable_stock'   => 0,
        ])->assertStatus(403);

        postJson(route('admin.catalog.products.raas.plans.store', $product->id), [
            'name'            => '越权方案',
            'period_unit'     => 'day',
            'min_days'        => 1,
            'max_days'        => 7,
            'base_price_yuan' => 500,
        ])->assertStatus(403);
    } finally {
        DB::table('product_flat')->where('product_id', $product->id)->delete();
        $product->delete();
        $roleId = $limitedAdmin->role_id;
        $limitedAdmin->delete();
        Role::query()->where('id', $roleId)->delete();
    }
});
