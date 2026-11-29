<?php

namespace Webkul\Admin\Http\Controllers\Catalog;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Shop\Services\Catalog\CatalogDetailConfigService;

/**
 * 总后台「详情保障与 FAQ」配置控制器。
 *
 * 维护机器详情页全局默认的服务保障横幅图、三类业务（租赁/购买/配件）保障条款及常见问题列表，
 * 保存后通过 `/api/tob-catalog`、`/api/brands` 与 `/api/catalog/detail-config` 实时下发至买家端。
 */
class CatalogDetailConfigController extends Controller
{
    public function __construct(protected CatalogDetailConfigService $configService) {}

    public function edit()
    {
        return view('admin::catalog.detail-config.edit', [
            'config'   => $this->configService->getPublicConfig(),
            'defaults' => CatalogDetailConfigService::defaultConfig(),
        ]);
    }

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.detail-config.edit')) {
            abort(403, '无权修改详情保障与 FAQ 配置。');
        }

        $validated = $request->validate([
            'guarantee_banner_enabled'               => ['nullable', 'boolean'],
            'guarantee_banner_url'                   => ['nullable', 'string', 'max:500'],
            'banner_file'                            => ['nullable', 'image', 'mimes:webp,png,jpg,jpeg', 'max:4096'],
            'reset_banner'                           => ['nullable', 'boolean'],
            'guarantee_scope_note'                   => ['nullable', 'string', 'max:200'],
            'official_accessory_title'               => ['nullable', 'string', 'max:80'],
            'service_configs'                        => ['nullable', 'array'],
            'service_configs.*.title'                => ['nullable', 'string', 'max:80'],
            'service_configs.*.items'                => ['nullable', 'array', 'max:10'],
            'service_configs.*.items.*.label'        => ['nullable', 'string', 'max:24'],
            'service_configs.*.items.*.value'        => ['nullable', 'string', 'max:160'],
            'faq_list'                               => ['nullable', 'array', 'max:20'],
            'faq_list.*.q'                           => ['nullable', 'string', 'max:120'],
            'faq_list.*.a'                           => ['nullable', 'string', 'max:600'],
            'faq_present'                            => ['nullable', 'boolean'],
        ]);

        $uploadedPath = null;
        if ($request->hasFile('banner_file') && $request->file('banner_file')->isValid()) {
            $uploadedPath = $request->file('banner_file')->store('catalog-detail-banners', 'public');
        }

        $payload = $validated;
        $payload['guarantee_banner_enabled'] = $request->boolean('guarantee_banner_enabled');

        // 若表单显式提交且清空了所有 FAQ 行，保留空数组以表达“隐藏通用 FAQ”
        if ($request->boolean('faq_present') && ! array_key_exists('faq_list', $payload)) {
            $payload['faq_list'] = [];
        }

        $saved = $this->configService->saveGlobalConfig(
            $payload,
            $uploadedPath,
            $request->boolean('reset_banner')
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => '详情保障横幅、服务条款与 FAQ 配置已保存。',
                'data'    => $saved,
            ]);
        }

        return redirect()
            ->route('admin.catalog.detail-config.edit')
            ->with('success', '详情保障横幅、服务条款与 FAQ 配置已保存并实时生效。');
    }

    public function reset(Request $request): RedirectResponse|JsonResponse
    {
        if (! bouncer()->hasPermission('catalog.detail-config.edit')) {
            abort(403, '无权修改详情保障与 FAQ 配置。');
        }

        $defaults = $this->configService->resetGlobalConfig();

        if ($request->expectsJson()) {
            return response()->json([
                'message' => '已恢复默认配置。',
                'data'    => $defaults,
            ]);
        }

        return redirect()
            ->route('admin.catalog.detail-config.edit')
            ->with('success', '已恢复平台默认保障横幅、服务条款与 FAQ 配置。');
    }
}
