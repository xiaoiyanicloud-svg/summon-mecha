<?php

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Webkul\Core\Models\CoreConfig;

/**
 * 机器详情页「服务保障横幅、保障条款与常见问题 FAQ」单一配置服务。
 *
 * 存储策略：
 * - 全局默认配置存储在 Bagisto 原生 `core_config`（code = `catalog.raas_detail.config_json`）；
 * - 单商品可选覆盖存储在 `core_config`（code = `catalog.raas_detail.product.{id}`），无任何覆盖项时自动清理记录；
 * - 未配置或数据表未就绪时自动回退至标准默认值，保证前后端展示一致、无硬编码双份漂移。
 */
class CatalogDetailConfigService
{
    public const GLOBAL_CONFIG_CODE = 'catalog.raas_detail.config_json';

    public const PRODUCT_OVERRIDE_PREFIX = 'catalog.raas_detail.product.';

    public const SERVICE_MODES = ['rent', 'buy', 'accessory'];

    public const BANNER_MODES = ['inherit', 'custom', 'hidden'];

    public static function defaultConfig(): array
    {
        return [
            'guarantee_banner_enabled' => true,
            'guarantee_banner_url'     => '/static/baoxian.webp',
            'guarantee_scope_note'     => '具体承保、运费及服务条款以订单结算确认与页面标注为准',
            'official_accessory_title' => '官方自营・平台保障',
            'service_configs'          => [
                'rent' => [
                    'title' => '租售・平台保障',
                    'items' => [
                        ['label' => '交付', 'value' => '支持物流配送或工程师现场交付（以商品与合同约定为准）'],
                        ['label' => '服务区域', 'value' => '覆盖区域及档期以提交订单后商户承接确认为准'],
                    ],
                ],
                'buy' => [
                    'title' => '平台核验・履约可追溯',
                    'items' => [
                        ['label' => '交付', 'value' => '交期与配送方案以商品页标注及商户确认为准'],
                        ['label' => '质保', 'value' => '按原厂或授权商户质保条款执行'],
                        ['label' => '售后', 'value' => '支持平台维保协调与合规争议处理'],
                    ],
                ],
                'accessory' => [
                    'title' => '平台严选・服务可追溯',
                    'items' => [
                        ['label' => '配送', 'value' => '以商品页标注的交期为准'],
                        ['label' => '安装', 'value' => '支持预约工程师,是否可上门以详情页标注为准'],
                        ['label' => '售后', 'value' => '按商品页标注的质保与退换规则执行'],
                    ],
                ],
            ],
            'faq_list' => [
                [
                    'q' => '如何租用或批量下单？',
                    'a' => '可在商品详情选择起租日期与租期提交租赁订单，也可点击「+方案」多选机型合并下单。',
                ],
                [
                    'q' => '下单后多久安排交付与档期？',
                    'a' => '现货与服务排期以商品页标注及商户承接确认为准，大宗或定制项目以正式合同约定为准。',
                ],
                [
                    'q' => '是否提供技术支持与适配指导？',
                    'a' => '支持平台及授权商户提供对接调试、操作培训与售后维保协调，具体以商品与机型参数为准。',
                ],
                [
                    'q' => '付款与对公结算有哪些方式？',
                    'a' => '支持平台在线支付方式及企业对公结算，具体结算与开票条款可在订单确认时查看。',
                ],
            ],
        ];
    }

    /**
     * 读取后台原始存储数组（无记录时返回空数组）。
     */
    public function getRawGlobalRecord(): array
    {
        if (! Schema::hasTable('core_config')) {
            return [];
        }

        $raw = CoreConfig::query()
            ->where('code', self::GLOBAL_CONFIG_CODE)
            ->whereNull('channel_code')
            ->whereNull('locale_code')
            ->orderByDesc('id')
            ->value('value');

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 返回面向公开 API 与前台使用的标准化配置。
     */
    public function getPublicConfig(): array
    {
        $stored = $this->getRawGlobalRecord();

        return $this->normalizeGlobalConfig($stored);
    }

    /**
     * 保存全局配置（供总后台使用）。
     */
    public function saveGlobalConfig(
        array $input,
        ?string $uploadedStoragePath = null,
        bool $resetBanner = false
    ): array {
        $existing = $this->getRawGlobalRecord();
        $oldStoragePath = isset($existing['banner_storage_path']) && is_string($existing['banner_storage_path'])
            ? $existing['banner_storage_path']
            : null;

        $defaults = self::defaultConfig();
        $bannerStoragePath = $oldStoragePath;

        if ($uploadedStoragePath !== null && $uploadedStoragePath !== '') {
            if ($oldStoragePath && $oldStoragePath !== $uploadedStoragePath) {
                $this->deleteStoredBannerQuietly($oldStoragePath);
            }
            $bannerStoragePath = $uploadedStoragePath;
            $bannerUrl = Storage::disk('public')->url($uploadedStoragePath);
        } elseif ($resetBanner) {
            if ($oldStoragePath) {
                $this->deleteStoredBannerQuietly($oldStoragePath);
            }
            $bannerStoragePath = null;
            $bannerUrl = $defaults['guarantee_banner_url'];
        } else {
            $rawUrl = array_key_exists('guarantee_banner_url', $input)
                ? $this->sanitizeBannerUrl((string) $input['guarantee_banner_url'])
                : '';
            if ($rawUrl !== '') {
                // 若管理员手填了新的自定义 URL（且不再指向旧上传文件），释放旧存储路径绑定
                if ($oldStoragePath && $rawUrl !== Storage::disk('public')->url($oldStoragePath)) {
                    $this->deleteStoredBannerQuietly($oldStoragePath);
                    $bannerStoragePath = null;
                }
                $bannerUrl = $rawUrl;
            } elseif ($bannerStoragePath) {
                $bannerUrl = Storage::disk('public')->url($bannerStoragePath);
            } else {
                $bannerUrl = $defaults['guarantee_banner_url'];
            }
        }

        $serviceConfigs = [];
        $rawServices = is_array($input['service_configs'] ?? null) ? $input['service_configs'] : [];
        foreach (self::SERVICE_MODES as $mode) {
            $modeInput = is_array($rawServices[$mode] ?? null) ? $rawServices[$mode] : [];
            $defaultMode = $defaults['service_configs'][$mode];

            $title = $this->cleanText($modeInput['title'] ?? '', 80);
            if ($title === '') {
                $title = $defaultMode['title'];
            }

            $items = array_key_exists('items', $modeInput) && is_array($modeInput['items'])
                ? $this->sanitizeServiceItems($modeInput['items'])
                : $defaultMode['items'];

            if ($items === []) {
                $items = $defaultMode['items'];
            }

            $serviceConfigs[$mode] = [
                'title' => $title,
                'items' => $items,
            ];
        }

        $hasFaqKey = array_key_exists('faq_list', $input) && is_array($input['faq_list']);
        $faqList = $hasFaqKey
            ? $this->sanitizeFaqItems($input['faq_list'])
            : $defaults['faq_list'];

        $scopeNote = array_key_exists('guarantee_scope_note', $input)
            ? $this->cleanText($input['guarantee_scope_note'], 200)
            : $defaults['guarantee_scope_note'];

        $officialAccTitle = $this->cleanText($input['official_accessory_title'] ?? '', 80);
        if ($officialAccTitle === '') {
            $officialAccTitle = $defaults['official_accessory_title'];
        }

        $payload = [
            'guarantee_banner_enabled' => isset($input['guarantee_banner_enabled'])
                ? (bool) $input['guarantee_banner_enabled']
                : true,
            'guarantee_banner_url'     => $bannerUrl,
            'banner_storage_path'      => $bannerStoragePath,
            'guarantee_scope_note'     => $scopeNote,
            'official_accessory_title' => $officialAccTitle,
            'service_configs'          => $serviceConfigs,
            'faq_list'                 => $faqList,
        ];

        $this->upsertCoreConfigRow(
            self::GLOBAL_CONFIG_CODE,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $this->normalizeGlobalConfig($payload);
    }

    /**
     * 恢复平台默认保障与 FAQ 配置。
     */
    public function resetGlobalConfig(): array
    {
        $existing = $this->getRawGlobalRecord();
        if (! empty($existing['banner_storage_path']) && is_string($existing['banner_storage_path'])) {
            $this->deleteStoredBannerQuietly($existing['banner_storage_path']);
        }

        if (Schema::hasTable('core_config')) {
            CoreConfig::query()
                ->where('code', self::GLOBAL_CONFIG_CODE)
                ->whereNull('channel_code')
                ->whereNull('locale_code')
                ->delete();
        }

        return self::defaultConfig();
    }

    public static function productConfigCode(int $productId): string
    {
        return self::PRODUCT_OVERRIDE_PREFIX.$productId;
    }

    /**
     * 获取单商品覆盖配置（未配置时返回 null）。
     */
    public function getProductOverride(int $productId): ?array
    {
        $map = $this->loadProductOverrides([$productId]);

        return $map[$productId] ?? null;
    }

    /**
     * 批量加载多商品详情覆盖配置（避免列表接口 N+1 查询）。
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function loadProductOverrides(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id) => $id > 0)));
        if ($ids === [] || ! Schema::hasTable('core_config')) {
            return [];
        }

        $codeToId = [];
        foreach ($ids as $id) {
            $codeToId[self::productConfigCode($id)] = $id;
        }

        $rows = DB::table('core_config')
            ->whereIn('code', array_keys($codeToId))
            ->whereNull('channel_code')
            ->whereNull('locale_code')
            ->orderBy('id')
            ->get(['code', 'value']);

        $out = [];
        foreach ($rows as $row) {
            $pid = $codeToId[$row->code] ?? null;
            if (! $pid || ! is_string($row->value) || trim($row->value) === '') {
                continue;
            }
            $decoded = json_decode($row->value, true);
            if (! is_array($decoded)) {
                continue;
            }
            $normalized = $this->normalizeProductOverride($decoded);
            if ($normalized !== null) {
                $out[$pid] = $normalized;
            }
        }

        return $out;
    }

    /**
     * 保存或清空单个商品的详情页保障/FAQ覆盖（所有字段均为空/继承全局时自动删除记录）。
     */
    public function saveProductOverride(int $productId, array $input): ?array
    {
        if ($productId <= 0 || ! Schema::hasTable('core_config')) {
            return null;
        }

        $bannerMode = (string) ($input['banner_mode'] ?? 'inherit');
        if (! in_array($bannerMode, self::BANNER_MODES, true)) {
            $bannerMode = 'inherit';
        }

        $bannerUrl = $bannerMode === 'custom'
            ? $this->sanitizeBannerUrl((string) ($input['guarantee_banner_url'] ?? ''))
            : '';

        if ($bannerMode === 'custom' && $bannerUrl === '') {
            $bannerMode = 'inherit';
        }

        $scopeNote = $this->cleanText($input['guarantee_scope_note'] ?? '', 200);
        $serviceTitle = $this->cleanText($input['service_title'] ?? '', 80);
        $serviceItems = is_array($input['service_items'] ?? null)
            ? $this->sanitizeServiceItems($input['service_items'])
            : [];
        $faqList = is_array($input['faq_list'] ?? null)
            ? $this->sanitizeFaqItems($input['faq_list'])
            : [];

        $raw = [
            'banner_mode'          => $bannerMode,
            'guarantee_banner_url' => $bannerUrl !== '' ? $bannerUrl : null,
            'guarantee_scope_note' => $scopeNote !== '' ? $scopeNote : null,
            'service_title'        => $serviceTitle !== '' ? $serviceTitle : null,
            'service_items'        => $serviceItems !== [] ? $serviceItems : null,
            'faq_list'             => $faqList !== [] ? $faqList : null,
        ];

        $normalized = $this->normalizeProductOverride($raw);
        $code = self::productConfigCode($productId);

        if ($normalized === null) {
            CoreConfig::query()
                ->where('code', $code)
                ->whereNull('channel_code')
                ->whereNull('locale_code')
                ->delete();

            return null;
        }

        $this->upsertCoreConfigRow(
            $code,
            json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $normalized;
    }

    public function normalizeGlobalConfig(array $stored): array
    {
        $defaults = self::defaultConfig();

        $enabled = array_key_exists('guarantee_banner_enabled', $stored)
            ? (bool) $stored['guarantee_banner_enabled']
            : $defaults['guarantee_banner_enabled'];

        $bannerUrl = '';
        if (! empty($stored['banner_storage_path']) && is_string($stored['banner_storage_path'])) {
            $bannerUrl = Storage::disk('public')->url($stored['banner_storage_path']);
        }
        if ($bannerUrl === '' && ! empty($stored['guarantee_banner_url'])) {
            $bannerUrl = $this->sanitizeBannerUrl((string) $stored['guarantee_banner_url']);
        }
        if ($bannerUrl === '') {
            $bannerUrl = $defaults['guarantee_banner_url'];
        }

        $scopeNote = array_key_exists('guarantee_scope_note', $stored)
            ? $this->cleanText($stored['guarantee_scope_note'], 200)
            : $defaults['guarantee_scope_note'];

        $officialTitle = $this->cleanText($stored['official_accessory_title'] ?? '', 80);
        if ($officialTitle === '') {
            $officialTitle = $defaults['official_accessory_title'];
        }

        $serviceConfigs = [];
        $storedServices = is_array($stored['service_configs'] ?? null) ? $stored['service_configs'] : [];
        foreach (self::SERVICE_MODES as $mode) {
            $defaultMode = $defaults['service_configs'][$mode];
            $rawMode = is_array($storedServices[$mode] ?? null) ? $storedServices[$mode] : [];

            $title = $this->cleanText($rawMode['title'] ?? '', 80);
            if ($title === '') {
                $title = $defaultMode['title'];
            }

            $items = is_array($rawMode['items'] ?? null)
                ? $this->sanitizeServiceItems($rawMode['items'])
                : [];
            if ($items === []) {
                $items = $defaultMode['items'];
            }

            $serviceConfigs[$mode] = [
                'title' => $title,
                'items' => $items,
            ];
        }

        $faqList = array_key_exists('faq_list', $stored) && is_array($stored['faq_list'])
            ? $this->sanitizeFaqItems($stored['faq_list'])
            : $defaults['faq_list'];

        return [
            'guarantee_banner_enabled' => $enabled,
            'guarantee_banner_url'     => $bannerUrl,
            'guarantee_scope_note'     => $scopeNote,
            'official_accessory_title' => $officialTitle,
            'service_configs'          => $serviceConfigs,
            'faq_list'                 => $faqList,
        ];
    }

    public function normalizeProductOverride(array $stored): ?array
    {
        $bannerMode = (string) ($stored['banner_mode'] ?? 'inherit');
        if (! in_array($bannerMode, self::BANNER_MODES, true)) {
            $bannerMode = 'inherit';
        }

        $bannerUrl = $bannerMode === 'custom'
            ? $this->sanitizeBannerUrl((string) ($stored['guarantee_banner_url'] ?? ''))
            : '';

        if ($bannerMode === 'custom' && $bannerUrl === '') {
            $bannerMode = 'inherit';
        }

        $scopeNote = $this->cleanText($stored['guarantee_scope_note'] ?? '', 200);
        $serviceTitle = $this->cleanText($stored['service_title'] ?? '', 80);
        $serviceItems = is_array($stored['service_items'] ?? null)
            ? $this->sanitizeServiceItems($stored['service_items'])
            : [];
        $faqList = is_array($stored['faq_list'] ?? null)
            ? $this->sanitizeFaqItems($stored['faq_list'])
            : [];

        $hasAnyOverride = $bannerMode !== 'inherit'
            || $scopeNote !== ''
            || $serviceTitle !== ''
            || $serviceItems !== []
            || $faqList !== [];

        if (! $hasAnyOverride) {
            return null;
        }

        return [
            'banner_mode'              => $bannerMode,
            'guarantee_banner_enabled' => $bannerMode === 'hidden' ? false : ($bannerMode === 'custom' ? true : null),
            'guarantee_banner_url'     => $bannerMode === 'custom' ? $bannerUrl : null,
            'guarantee_scope_note'     => $scopeNote !== '' ? $scopeNote : null,
            'service_title'            => $serviceTitle !== '' ? $serviceTitle : null,
            'service_items'            => $serviceItems !== [] ? $serviceItems : null,
            'faq_list'                 => $faqList !== [] ? $faqList : null,
        ];
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, array{label: string, value: string}>
     */
    public function sanitizeServiceItems(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = $this->cleanText($row['label'] ?? '', 24);
            $value = $this->cleanText($row['value'] ?? '', 160);
            if ($value === '') {
                continue;
            }
            $items[] = ['label' => $label, 'value' => $value];
            if (count($items) >= 10) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, array{q: string, a: string}>
     */
    public function sanitizeFaqItems(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $q = $this->cleanText($row['q'] ?? '', 120);
            $a = $this->cleanText($row['a'] ?? '', 600);
            if ($q === '' || $a === '') {
                continue;
            }
            $items[] = ['q' => $q, 'a' => $a];
            if (count($items) >= 20) {
                break;
            }
        }

        return $items;
    }

    public function sanitizeBannerUrl(string $raw): string
    {
        $url = trim($raw);
        if ($url === '' || mb_strlen($url) > 500) {
            return '';
        }

        if (preg_match('/^(javascript|data|vbscript):/i', $url)) {
            return '';
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        if (preg_match('#^https?://[^\s<>"]+$#i', $url)) {
            return $url;
        }

        return '';
    }

    private function cleanText(mixed $raw, int $maxLen): string
    {
        if (! is_scalar($raw)) {
            return '';
        }

        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim((string) $raw)) ?? '';

        return mb_substr($clean, 0, $maxLen);
    }

    private function upsertCoreConfigRow(string $code, string $jsonValue): void
    {
        if (! Schema::hasTable('core_config')) {
            return;
        }

        $existing = CoreConfig::query()
            ->where('code', $code)
            ->whereNull('channel_code')
            ->whereNull('locale_code')
            ->orderByDesc('id')
            ->get();

        if ($existing->isNotEmpty()) {
            $primary = $existing->first();
            $primary->update(['value' => $jsonValue]);

            if ($existing->count() > 1) {
                CoreConfig::query()
                    ->whereIn('id', $existing->slice(1)->pluck('id')->all())
                    ->delete();
            }

            return;
        }

        CoreConfig::create([
            'code'         => $code,
            'value'        => $jsonValue,
            'channel_code' => null,
            'locale_code'  => null,
        ]);
    }

    private function deleteStoredBannerQuietly(string $storagePath): void
    {
        try {
            if ($storagePath !== '' && Storage::disk('public')->exists($storagePath)) {
                Storage::disk('public')->delete($storagePath);
            }
        } catch (\Throwable) {
            // 文件清理异常不阻断主配置保存
        }
    }
}
