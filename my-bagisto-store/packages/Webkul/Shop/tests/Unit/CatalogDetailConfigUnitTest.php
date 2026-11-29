<?php

use Webkul\Shop\Services\Catalog\CatalogDetailConfigService;

it('提供与前台兜底完全一致的默认详情保障与 FAQ 配置', function () {
    $defaults = CatalogDetailConfigService::defaultConfig();

    expect($defaults['guarantee_banner_enabled'])->toBeTrue()
        ->and($defaults['guarantee_banner_url'])->toBe('/static/baoxian.webp')
        ->and($defaults['official_accessory_title'])->toBe('官方自营・平台保障')
        ->and($defaults['service_configs'])->toHaveKeys(['rent', 'buy', 'accessory'])
        ->and($defaults['faq_list'])->toHaveCount(4);
});

it('严格拦截危险协议与协议相对 URL，仅放行站内路径与 http/https', function () {
    $svc = new CatalogDetailConfigService;

    expect($svc->sanitizeBannerUrl('javascript:alert(1)'))->toBe('')
        ->and($svc->sanitizeBannerUrl('DATA:text/html,<script>alert(1)</script>'))->toBe('')
        ->and($svc->sanitizeBannerUrl('vbscript:msgbox(1)'))->toBe('')
        ->and($svc->sanitizeBannerUrl('//evil.example.com/phish.webp'))->toBe('')
        ->and($svc->sanitizeBannerUrl('/static/baoxian.webp'))->toBe('/static/baoxian.webp')
        ->and($svc->sanitizeBannerUrl('/storage/catalog-detail-banners/a.webp'))->toBe('/storage/catalog-detail-banners/a.webp')
        ->and($svc->sanitizeBannerUrl('https://cdn.example.com/banner.webp'))->toBe('https://cdn.example.com/banner.webp');
});

it('标准化全局配置时过滤空白条目、保留显式空 FAQ 列表并为缺失板块回填默认值', function () {
    $svc = new CatalogDetailConfigService;

    $normalized = $svc->normalizeGlobalConfig([
        'guarantee_banner_enabled' => false,
        'guarantee_banner_url'     => 'javascript:evil()',
        'guarantee_scope_note'     => '  自定义范围底注  ',
        'service_configs'          => [
            'rent' => [
                'title' => '定制租赁保障',
                'items' => [
                    ['label' => '交付', 'value' => '专车直达'],
                    ['label' => '空值项', 'value' => '   '],
                ],
            ],
        ],
        'faq_list'                 => [],
    ]);

    expect($normalized['guarantee_banner_enabled'])->toBeFalse()
        ->and($normalized['guarantee_banner_url'])->toBe('/static/baoxian.webp')
        ->and($normalized['guarantee_scope_note'])->toBe('自定义范围底注')
        ->and($normalized['service_configs']['rent']['title'])->toBe('定制租赁保障')
        ->and($normalized['service_configs']['rent']['items'])->toHaveCount(1)
        ->and($normalized['service_configs']['buy']['title'])->toBe('平台核验・履约可追溯')
        ->and($normalized['faq_list'])->toBe([]);
});

it('单品详情覆盖在全部为继承/空值时返回 null，有实质覆盖时返回标准化结构', function () {
    $svc = new CatalogDetailConfigService;

    expect($svc->normalizeProductOverride([
        'banner_mode'          => 'inherit',
        'guarantee_scope_note' => '   ',
        'service_items'        => [['label' => '空', 'value' => '']],
        'faq_list'             => [['q' => '只有问题', 'a' => '']],
    ]))->toBeNull();

    // custom 模式未填有效 URL 时自动退回 inherit
    expect($svc->normalizeProductOverride([
        'banner_mode'          => 'custom',
        'guarantee_banner_url' => 'javascript:void(0)',
    ]))->toBeNull();

    $hidden = $svc->normalizeProductOverride([
        'banner_mode'   => 'hidden',
        'service_title' => '单品VIP保障',
        'faq_list'      => [
            ['q' => '支持夜场吗？', 'a' => '支持 24h 技术排班。'],
        ],
    ]);

    expect($hidden)->not->toBeNull()
        ->and($hidden['banner_mode'])->toBe('hidden')
        ->and($hidden['guarantee_banner_enabled'])->toBeFalse()
        ->and($hidden['service_title'])->toBe('单品VIP保障')
        ->and($hidden['faq_list'])->toHaveCount(1);
});
