{{--
    总后台商品编辑 · RaaS 租售扩展、技术参数、阶梯租期方案与单品详情覆盖面板。

    除纯技能（skill）分类外均显示（覆盖整机租赁 rent / 整机购买 buy / 租售 tob / 配件 accessory）。
    外层已是 <x-admin::form>，此处与 accessory-profile / skill-package 一致，采用 fetch + CSRF 提交。
--}}
@php
    $hasExtTable = \Illuminate\Support\Facades\Schema::hasTable('merchant_product_exts');
    $hasPlanTable = \Illuminate\Support\Facades\Schema::hasTable('merchant_rental_plans');

    $skillCategoryId = \Webkul\Category\Models\Category::query()
        ->whereHas('translations', fn ($q) => $q->where('slug', 'skill'))
        ->value('id');
    $skillChildIds = $skillCategoryId
        ? \Webkul\Category\Models\Category::query()->where('parent_id', $skillCategoryId)->pluck('id')->all()
        : [];
    $isSkillProduct = $skillCategoryId
        && \Illuminate\Support\Facades\DB::table('product_categories')
            ->where('product_id', $product->id)
            ->whereIn('category_id', [$skillCategoryId, ...$skillChildIds])
            ->exists();

    $showRaasPanel = $hasExtTable && ! $isSkillProduct;

    $raasExt = $showRaasPanel
        ? \Webkul\Shop\Models\MerchantProductExt::query()->where('product_id', $product->id)->first()
        : null;

    $raasPlans = ($showRaasPanel && $hasPlanTable)
        ? \Webkul\Shop\Models\MerchantRentalPlan::query()
            ->where('product_id', $product->id)
            ->orderBy('min_days')
            ->orderBy('id')
            ->get()
        : collect();

    $raasDeviceModels = ($showRaasPanel && \Illuminate\Support\Facades\Schema::hasTable('device_model'))
        ? \Webkul\Shop\Models\DeviceModel::query()->orderBy('sort_order')->orderBy('id')->get()
        : collect();

    $raasDetailOverride = $showRaasPanel
        ? app(\Webkul\Shop\Services\Catalog\CatalogDetailConfigService::class)->getProductOverride((int) $product->id)
        : null;

    // 推断默认类型与库存，避免未创建扩展记录的商品首次保存把双轨库存误置 0
    $productSlugs = $showRaasPanel && \Illuminate\Support\Facades\Schema::hasTable('category_translations')
        ? \Illuminate\Support\Facades\DB::table('product_categories as pc')
            ->join('category_translations as ct', 'ct.category_id', '=', 'pc.category_id')
            ->where('pc.product_id', $product->id)
            ->pluck('ct.slug')
            ->map(fn ($s) => strtolower((string) $s))
            ->unique()
            ->all()
        : [];

    $inferredType = in_array('rent', $productSlugs, true)
        ? \Webkul\Shop\Models\MerchantProductExt::TYPE_RENTAL_ROBOT
        : (in_array('accessory', $productSlugs, true)
            ? \Webkul\Shop\Models\MerchantProductExt::TYPE_ACCESSORY
            : \Webkul\Shop\Models\MerchantProductExt::TYPE_SALE_ROBOT);

    $inferredFulfillment = $inferredType === \Webkul\Shop\Models\MerchantProductExt::TYPE_RENTAL_ROBOT
        ? 'rental'
        : 'sale';

    $bagistoQtySum = ($showRaasPanel && \Illuminate\Support\Facades\Schema::hasTable('product_inventories'))
        ? (int) \Illuminate\Support\Facades\DB::table('product_inventories')->where('product_id', $product->id)->sum('qty')
        : 0;

    $curProductType = $raasExt->product_type ?? $inferredType;
    $curFulfillment = $raasExt->fulfillment_type ?? $inferredFulfillment;
    $curPriceYuan = $raasExt ? number_format(((int) $raasExt->price_cents) / 100, 2, '.', '') : number_format((float) ($product->price ?? 0), 2, '.', '');
    $curDailyRentYuan = ($raasExt && (int) $raasExt->daily_rent_cents > 0)
        ? number_format(((int) $raasExt->daily_rent_cents) / 100, 2, '.', '')
        : ($curProductType === 'rental_robot' ? number_format((float) ($product->price ?? 0), 2, '.', '') : '');
    $curDepositYuan = ($raasExt && (int) $raasExt->deposit_cents > 0)
        ? number_format(((int) $raasExt->deposit_cents) / 100, 2, '.', '')
        : '';
    $curMinRentDays = $raasExt ? (int) ($raasExt->min_rent_days ?? 1) : 1;
    $curSellableStock = $raasExt ? (int) ($raasExt->sellable_stock ?? 0) : ($curFulfillment !== 'rental' ? $bagistoQtySum : 0);
    $curRentableStock = $raasExt ? (int) ($raasExt->rentable_stock ?? 0) : ($curFulfillment !== 'sale' ? $bagistoQtySum : 0);
    $curSafetyStock = $raasExt ? (int) ($raasExt->safety_stock ?? 0) : 0;
    $curShelfStatus = $raasExt->shelf_status ?? 'on_shelf';
    $selectedModelCodes = is_array($raasExt?->compatible_models) ? $raasExt->compatible_models : [];

    $paramRows = [];
    if ($raasExt && is_array($raasExt->param_specs) && $raasExt->param_specs !== []) {
        foreach ($raasExt->param_specs as $k => $v) {
            if (is_array($v) && isset($v['name'])) {
                $paramRows[] = ['name' => (string) $v['name'], 'value' => (string) ($v['value'] ?? '')];
            } elseif (is_string($k)) {
                $paramRows[] = ['name' => $k, 'value' => is_scalar($v) ? (string) $v : ''];
            }
        }
    }
    if ($paramRows === []) {
        $paramRows = [
            ['name' => '自由度/关节', 'value' => ''],
            ['name' => '续航时间', 'value' => ''],
            ['name' => '额定负载', 'value' => ''],
        ];
    }

    $periodLabels = [
        'day'     => '按天 (day)',
        'week'    => '按周 (week)',
        'month'   => '按月 (month)',
        'quarter' => '按季 (quarter)',
    ];
    $ovBannerMode = $raasDetailOverride['banner_mode'] ?? 'inherit';
    $ovServiceItems = is_array($raasDetailOverride['service_items'] ?? null) ? $raasDetailOverride['service_items'] : [];
    $ovFaqList = is_array($raasDetailOverride['faq_list'] ?? null) ? $raasDetailOverride['faq_list'] : [];
@endphp

@if ($showRaasPanel)
    <div class="box-shadow rounded bg-white p-4 dark:bg-gray-900" id="raas-profile-panel">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="text-base font-semibold text-gray-800 dark:text-white">RaaS 租售扩展、技术参数与阶梯方案</p>
                <p class="text-xs text-gray-500">
                    买家端详情页「4 格亮点卡、全部参数抽屉、起租规则、阶梯方案与押金」直接读取此处配置，与商家后台实时互通。
                </p>
            </div>
            <span class="rounded bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-800 dark:bg-blue-900/40 dark:text-blue-200">
                @if ($raasExt && (int) $raasExt->seller_id > 0)
                    入驻商家商品（Seller #{{ $raasExt->seller_id }} · v{{ $raasExt->version }}）
                @elseif ($raasExt)
                    平台自营已启用扩展（v{{ $raasExt->version }}）
                @else
                    尚未建立扩展记录（保存后自动启用）
                @endif
            </span>
        </div>

        {{-- 1. 基础租售价格、押金与双轨库存 --}}
        <div class="mt-4 grid gap-3 md:grid-cols-3">
            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">RaaS 商品类型</span>
                <select id="raas-product-type" class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    @foreach (\Webkul\Shop\Models\MerchantProductExt::TYPE_LABELS as $val => $label)
                        <option value="{{ $val }}" @selected($curProductType === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">履约模式</span>
                <select id="raas-fulfillment-type" class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <option value="rental" @selected($curFulfillment === 'rental')>仅租赁（rental）</option>
                    <option value="sale" @selected($curFulfillment === 'sale')>仅售卖（sale）</option>
                    <option value="both" @selected($curFulfillment === 'both')>可租可售（both）</option>
                </select>
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">扩展上架状态</span>
                <select id="raas-shelf-status" class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <option value="on_shelf" @selected($curShelfStatus === 'on_shelf')>在售上架（on_shelf）</option>
                    <option value="off_shelf" @selected($curShelfStatus === 'off_shelf')>下架停售（off_shelf）</option>
                </select>
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">基准售价（元）</span>
                <input id="raas-price-yuan" type="number" min="0" step="0.01" value="{{ $curPriceYuan }}"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">基准日租金（元/天）</span>
                <input id="raas-daily-rent-yuan" type="number" min="0" step="0.01" value="{{ $curDailyRentYuan }}" placeholder="租赁必填"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">单台租赁押金（元）</span>
                <input id="raas-deposit-yuan" type="number" min="0" step="0.01" value="{{ $curDepositYuan }}" placeholder="0 表示免押或另议"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">最短起租天数（天）</span>
                <input id="raas-min-rent-days" type="number" min="1" max="3650" value="{{ $curMinRentDays }}"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">可租排期库存（台）</span>
                <input id="raas-rentable-stock" type="number" min="0" value="{{ $curRentableStock }}"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>

            <label class="block">
                <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">可售标品库存（台/件）</span>
                <input id="raas-sellable-stock" type="number" min="0" value="{{ $curSellableStock }}"
                       class="w-full rounded border px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
            </label>
        </div>

        <input id="raas-safety-stock" type="hidden" value="{{ $curSafetyStock }}">

        {{-- 2. 核心技术参数（驱动详情页 4 格亮点卡与参数抽屉） --}}
        <div class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-800">
            <div class="mb-2 flex items-center justify-between">
                <span class="text-xs font-semibold text-gray-700 dark:text-gray-200">核心技术参数（param_specs · 前 4 项优先展示在亮点卡）</span>
                <button type="button" onclick="raasAddParamRow()" class="text-xs font-medium text-blue-600 hover:underline">+ 新增参数项</button>
            </div>
            <div id="raas-param-list" class="grid gap-2 md:grid-cols-2">
                @foreach ($paramRows as $pRow)
                    <div class="flex items-center gap-1.5 raas-param-row">
                        <input type="text" data-role="param-name" value="{{ $pRow['name'] }}" maxlength="64" placeholder="参数名（如 自由度/关节）"
                               class="w-36 shrink-0 rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                        <input type="text" data-role="param-value" value="{{ $pRow['value'] }}" maxlength="200" placeholder="参数值（如 23 DoF）"
                               class="min-w-0 flex-1 rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                        <button type="button" onclick="this.closest('.raas-param-row').remove()" class="px-1 text-xs text-red-600 hover:underline">删</button>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- 3. 平台机型库关联（compatible_models） --}}
        @if ($raasDeviceModels->isNotEmpty())
            <div class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-800">
                <p class="mb-1.5 text-xs font-semibold text-gray-700 dark:text-gray-200">关联平台标准机型（device_model · 不勾选则按品牌自动聚合）</p>
                <div class="flex flex-wrap gap-3">
                    @foreach ($raasDeviceModels as $dm)
                        <label class="flex cursor-pointer items-center gap-1.5 rounded border border-gray-200 px-2.5 py-1 text-xs dark:border-gray-700 dark:text-gray-200">
                            <input type="checkbox" class="raas-compat-model" value="{{ $dm->model_code }}" @checked(in_array($dm->model_code, $selectedModelCodes, true))>
                            <span>{{ $dm->model_name }}（<code>{{ $dm->model_code }}</code>）</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- 4. 单品详情保障横幅 / 服务条款 / FAQ 可选覆盖 --}}
        <details class="mt-4 rounded border border-gray-200 p-3 dark:border-gray-700" @if($raasDetailOverride) open @endif>
            <summary class="cursor-pointer text-xs font-semibold text-gray-700 dark:text-gray-200">
                单商品详情保障横幅 / 服务条款 / FAQ 独立覆盖（可选，留空默认继承<a href="{{ route('admin.catalog.detail-config.edit') }}" target="_blank" class="ml-1 text-blue-600 underline">全局详情配置</a>）
            </summary>

            <div class="mt-3 space-y-3">
                <div class="grid gap-3 md:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">保障横幅图策略</span>
                        <select id="raas-ov-banner-mode" class="w-full rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                            <option value="inherit" @selected($ovBannerMode === 'inherit')>跟随全局配置</option>
                            <option value="custom" @selected($ovBannerMode === 'custom')>自定义专属横幅图</option>
                            <option value="hidden" @selected($ovBannerMode === 'hidden')>本商品隐藏横幅图</option>
                        </select>
                    </label>

                    <label class="block md:col-span-2">
                        <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">自定义横幅图片地址（选择「自定义专属横幅图」时生效）</span>
                        <input id="raas-ov-banner-url" type="text" maxlength="500" value="{{ $raasDetailOverride['guarantee_banner_url'] ?? '' }}"
                               placeholder="/static/baoxian.webp 或 https://..."
                               class="w-full rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    </label>
                </div>

                <div class="grid gap-3 md:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">单品专属保障弹窗标题（留空跟随全局）</span>
                        <input id="raas-ov-svc-title" type="text" maxlength="80" value="{{ $raasDetailOverride['service_title'] ?? '' }}"
                               class="w-full rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    </label>

                    <label class="block">
                        <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">单品专属保障范围底注（留空跟随全局）</span>
                        <input id="raas-ov-scope-note" type="text" maxlength="200" value="{{ $raasDetailOverride['guarantee_scope_note'] ?? '' }}"
                               class="w-full rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    </label>
                </div>

                <div>
                    <div class="mb-1.5 flex items-center justify-between">
                        <span class="text-xs text-gray-600 dark:text-gray-300">单品专属保障条款（留空则继承全局条款）</span>
                        <button type="button" onclick="raasAddOvSvcRow()" class="text-xs text-blue-600 hover:underline">+ 新增专属条款</button>
                    </div>
                    <div id="raas-ov-svc-list" class="space-y-1.5">
                        @foreach ($ovServiceItems as $sItem)
                            <div class="flex items-center gap-1.5 raas-ov-svc-row">
                                <input type="text" data-role="svc-label" value="{{ $sItem['label'] ?? '' }}" maxlength="24" placeholder="标签"
                                       class="w-24 shrink-0 rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                                <input type="text" data-role="svc-value" value="{{ $sItem['value'] ?? '' }}" maxlength="160" placeholder="条款内容"
                                       class="min-w-0 flex-1 rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                                <button type="button" onclick="this.closest('.raas-ov-svc-row').remove()" class="px-1 text-xs text-red-600">删</button>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div>
                    <div class="mb-1.5 flex items-center justify-between">
                        <span class="text-xs text-gray-600 dark:text-gray-300">单品专属常见问题 FAQ（留空则继承全局 FAQ）</span>
                        <button type="button" onclick="raasAddOvFaqRow()" class="text-xs text-blue-600 hover:underline">+ 新增专属问答</button>
                    </div>
                    <div id="raas-ov-faq-list" class="space-y-2">
                        @foreach ($ovFaqList as $fItem)
                            <div class="rounded border border-gray-200 p-2 dark:border-gray-700 raas-ov-faq-row">
                                <div class="mb-1 flex items-center justify-between gap-2">
                                    <input type="text" data-role="faq-q" value="{{ $fItem['q'] ?? '' }}" maxlength="120" placeholder="问题标题"
                                           class="min-w-0 flex-1 rounded border px-2 py-1 text-xs font-medium dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                                    <button type="button" onclick="this.closest('.raas-ov-faq-row').remove()" class="px-1 text-xs text-red-600">删除</button>
                                </div>
                                <textarea rows="2" data-role="faq-a" maxlength="600" placeholder="回答内容"
                                          class="w-full rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">{{ $fItem['a'] ?? '' }}</textarea>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </details>

        <div class="mt-4 flex items-center justify-between">
            <p id="raas-profile-msg" class="text-xs"></p>
            <button type="button" class="primary-button" onclick="raasSaveProfile()">保存 RaaS 扩展与单品配置</button>
        </div>

        {{-- 5. 租赁阶梯方案列表与维护 --}}
        @if ($hasPlanTable)
            <hr class="my-5 border-gray-200 dark:border-gray-700">

            <div class="mb-2 flex items-center justify-between">
                <div>
                    <p class="text-sm font-semibold text-gray-800 dark:text-white">租赁阶梯方案（merchant_rental_plans）</p>
                    <p class="text-xs text-gray-500">启用中的方案会实时展示在详情页「方案」胶囊栏，并参与租期上下限（min_days ~ max_days）校验</p>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-gray-500 dark:border-gray-700">
                            <th class="py-2 pr-2">方案名称 / 编码</th>
                            <th class="py-2 pr-2">周期</th>
                            <th class="py-2 pr-2">租期范围</th>
                            <th class="py-2 pr-2">基准租金</th>
                            <th class="py-2 pr-2">押金规则</th>
                            <th class="py-2 pr-2">状态</th>
                            <th class="py-2 text-right">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($raasPlans as $rp)
                            @php
                                $dRule = is_array($rp->deposit_rule) ? $rp->deposit_rule : [];
                                $rpBaseYuan = number_format(((int) $rp->base_price_cents) / 100, 2, '.', '');
                                $rpDepYuan = number_format(((int) ($dRule['deposit_cents'] ?? 0)) / 100, 2, '.', '');
                                $rpOverYuan = number_format(((int) ($dRule['overdue_daily_cents'] ?? 0)) / 100, 2, '.', '');
                                $rpBuyoutYuan = number_format(((int) ($dRule['buyout_price_cents'] ?? 0)) / 100, 2, '.', '');
                                $rpEditJson = json_encode([
                                    'id'                 => $rp->id,
                                    'name'               => $rp->name,
                                    'plan_code'          => $rp->plan_code,
                                    'period_unit'        => $rp->period_unit,
                                    'min_days'           => $rp->min_days,
                                    'max_days'           => $rp->max_days,
                                    'base_price_yuan'    => $rpBaseYuan,
                                    'deposit_mode'       => $dRule['mode'] ?? 'full',
                                    'deposit_yuan'       => $rpDepYuan,
                                    'overdue_daily_yuan' => $rpOverYuan,
                                    'buyout_price_yuan'  => $rpBuyoutYuan,
                                    'enabled'            => (bool) $rp->enabled,
                                ], JSON_UNESCAPED_UNICODE);
                            @endphp
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-2">
                                    <div class="font-medium text-gray-800 dark:text-white">{{ $rp->name }}</div>
                                    <code class="text-[11px] text-gray-400">{{ $rp->plan_code }}</code>
                                </td>
                                <td class="py-2 pr-2">{{ $periodLabels[$rp->period_unit] ?? $rp->period_unit }}</td>
                                <td class="py-2 pr-2">{{ $rp->min_days }} ~ {{ $rp->max_days }} 天</td>
                                <td class="py-2 pr-2 font-semibold">¥{{ $rpBaseYuan }}</td>
                                <td class="py-2 pr-2 text-gray-500">押 ¥{{ $rpDepYuan }} / 逾 ¥{{ $rpOverYuan }}</td>
                                <td class="py-2 pr-2">
                                    <button
                                        type="button"
                                        onclick="raasTogglePlan('{{ route('admin.catalog.products.raas.plans.toggle', [$product->id, $rp->id]) }}')"
                                        class="rounded px-2 py-0.5 text-[11px] font-medium {{ $rp->enabled ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-600' }}"
                                    >{{ $rp->enabled ? '已启用' : '已停用' }}</button>
                                </td>
                                <td class="py-2 text-right space-x-2">
                                    <button
                                        type="button"
                                        class="text-blue-600 hover:underline"
                                        data-plan="{{ $rpEditJson }}"
                                        onclick="raasEditPlan(JSON.parse(this.dataset.plan))"
                                    >编辑</button>
                                    <button
                                        type="button"
                                        class="text-red-600 hover:underline"
                                        onclick="raasDeletePlan('{{ route('admin.catalog.products.raas.plans.delete', [$product->id, $rp->id]) }}')"
                                    >删除</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-3 text-gray-400">暂无阶梯租赁方案，可在下方新增。</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4 rounded border border-dashed border-gray-300 p-3 dark:border-gray-600">
                <div class="mb-2 flex items-center justify-between">
                    <p id="raas-plan-form-title" class="text-xs font-medium text-gray-700 dark:text-gray-200">新增租赁阶梯方案</p>
                    <button type="button" id="raas-plan-cancel-edit" onclick="raasResetPlanForm()" class="hidden text-xs text-gray-500 hover:underline">取消编辑</button>
                </div>
                <input type="hidden" id="raas-plan-id" value="">

                <div class="grid gap-2.5 md:grid-cols-4">
                    <input id="raas-plan-name" type="text" maxlength="120" placeholder="方案名称（如 周租特惠计划）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <input id="raas-plan-code" type="text" maxlength="64" placeholder="方案编码（留空自动生成）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <select id="raas-plan-unit" class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                        @foreach ($periodLabels as $uKey => $uLabel)
                            <option value="{{ $uKey }}">{{ $uLabel }}</option>
                        @endforeach
                    </select>
                    <input id="raas-plan-base-price" type="number" min="0" step="0.01" placeholder="基准单期租金（元）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">

                    <input id="raas-plan-min-days" type="number" min="1" value="3" placeholder="最短租期（天）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <input id="raas-plan-max-days" type="number" min="1" value="90" placeholder="最长租期（天）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <input id="raas-plan-deposit" type="number" min="0" step="0.01" placeholder="方案押金（元，可空）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                    <input id="raas-plan-overdue" type="number" min="0" step="0.01" placeholder="逾期日费（元，可空）"
                           class="rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">
                </div>

                <input type="hidden" id="raas-plan-deposit-mode" value="full">
                <input type="hidden" id="raas-plan-buyout" value="0">

                <div class="mt-3 flex items-center justify-between">
                    <label class="flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300">
                        <input type="checkbox" id="raas-plan-enabled" checked>
                        保存后立即启用
                    </label>
                    <button type="button" class="secondary-button" onclick="raasSavePlan()">保存阶梯方案</button>
                </div>
            </div>
        @endif
    </div>

    @push('scripts')
        <script>
            window.__raasCsrf = '{{ csrf_token() }}';
            window.__raasProfileUrl = '{{ route('admin.catalog.products.raas.profile.update', $product->id) }}';
            window.__raasPlanStoreUrl = '{{ route('admin.catalog.products.raas.plans.store', $product->id) }}';

            window.raasMsg = function (text, ok) {
                var el = document.getElementById('raas-profile-msg');
                if (!el) return;
                el.textContent = text;
                el.className = 'text-xs ' + (ok ? 'text-green-700' : 'text-red-600');
            };

            window.raasRequest = function (url, method, body) {
                return fetch(url, {
                    method: method,
                    headers: {
                        'X-CSRF-TOKEN': window.__raasCsrf,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify(body || {})
                }).then(function (resp) {
                    return resp.json().catch(function () { return {}; }).then(function (data) {
                        if (!resp.ok) {
                            var firstErr = data.errors ? Object.values(data.errors)[0] : null;
                            var msg = (Array.isArray(firstErr) ? firstErr[0] : firstErr) || data.message || '操作失败';
                            throw new Error(msg);
                        }
                        return data;
                    });
                });
            };

            window.raasAddParamRow = function () {
                var box = document.getElementById('raas-param-list');
                if (!box) return;
                var div = document.createElement('div');
                div.className = 'flex items-center gap-1.5 raas-param-row';
                div.innerHTML =
                    '<input type="text" data-role="param-name" maxlength="64" placeholder="参数名" class="w-36 shrink-0 rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<input type="text" data-role="param-value" maxlength="200" placeholder="参数值" class="min-w-0 flex-1 rounded border px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<button type="button" onclick="this.closest(\'.raas-param-row\').remove()" class="px-1 text-xs text-red-600 hover:underline">删</button>';
                box.appendChild(div);
            };

            window.raasAddOvSvcRow = function () {
                var box = document.getElementById('raas-ov-svc-list');
                if (!box) return;
                var div = document.createElement('div');
                div.className = 'flex items-center gap-1.5 raas-ov-svc-row';
                div.innerHTML =
                    '<input type="text" data-role="svc-label" maxlength="24" placeholder="标签" class="w-24 shrink-0 rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<input type="text" data-role="svc-value" maxlength="160" placeholder="条款内容" class="min-w-0 flex-1 rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<button type="button" onclick="this.closest(\'.raas-ov-svc-row\').remove()" class="px-1 text-xs text-red-600">删</button>';
                box.appendChild(div);
            };

            window.raasAddOvFaqRow = function () {
                var box = document.getElementById('raas-ov-faq-list');
                if (!box) return;
                var div = document.createElement('div');
                div.className = 'rounded border border-gray-200 p-2 dark:border-gray-700 raas-ov-faq-row';
                div.innerHTML =
                    '<div class="mb-1 flex items-center justify-between gap-2">' +
                        '<input type="text" data-role="faq-q" maxlength="120" placeholder="问题标题" class="min-w-0 flex-1 rounded border px-2 py-1 text-xs font-medium dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                        '<button type="button" onclick="this.closest(\'.raas-ov-faq-row\').remove()" class="px-1 text-xs text-red-600">删除</button>' +
                    '</div>' +
                    '<textarea rows="2" data-role="faq-a" maxlength="600" placeholder="回答内容" class="w-full rounded border px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"></textarea>';
                box.appendChild(div);
            };

            window.raasSaveProfile = function () {
                var numOrNull = function (id) {
                    var el = document.getElementById(id);
                    if (!el) return null;
                    var v = el.value.trim();
                    return v === '' ? null : Number(v);
                };

                var params = [];
                document.querySelectorAll('#raas-param-list .raas-param-row').forEach(function (row) {
                    var n = row.querySelector('[data-role="param-name"]').value.trim();
                    var v = row.querySelector('[data-role="param-value"]').value.trim();
                    if (n && v) params.push({ name: n, value: v });
                });

                var models = [];
                document.querySelectorAll('.raas-compat-model:checked').forEach(function (cb) {
                    models.push(cb.value);
                });

                var ovSvc = [];
                document.querySelectorAll('#raas-ov-svc-list .raas-ov-svc-row').forEach(function (row) {
                    var l = row.querySelector('[data-role="svc-label"]').value.trim();
                    var v = row.querySelector('[data-role="svc-value"]').value.trim();
                    if (v) ovSvc.push({ label: l, value: v });
                });

                var ovFaq = [];
                document.querySelectorAll('#raas-ov-faq-list .raas-ov-faq-row').forEach(function (row) {
                    var q = row.querySelector('[data-role="faq-q"]').value.trim();
                    var a = row.querySelector('[data-role="faq-a"]').value.trim();
                    if (q && a) ovFaq.push({ q: q, a: a });
                });

                window.raasRequest(window.__raasProfileUrl, 'POST', {
                    product_type: document.getElementById('raas-product-type').value,
                    fulfillment_type: document.getElementById('raas-fulfillment-type').value,
                    shelf_status: document.getElementById('raas-shelf-status').value,
                    price_yuan: numOrNull('raas-price-yuan'),
                    daily_rent_yuan: numOrNull('raas-daily-rent-yuan'),
                    deposit_yuan: numOrNull('raas-deposit-yuan'),
                    min_rent_days: Number(document.getElementById('raas-min-rent-days').value || 1),
                    rentable_stock: Number(document.getElementById('raas-rentable-stock').value || 0),
                    sellable_stock: Number(document.getElementById('raas-sellable-stock').value || 0),
                    safety_stock: Number(document.getElementById('raas-safety-stock').value || 0),
                    compatible_models: models,
                    param_specs: params,
                    detail_override: {
                        banner_mode: document.getElementById('raas-ov-banner-mode').value,
                        guarantee_banner_url: document.getElementById('raas-ov-banner-url').value.trim(),
                        guarantee_scope_note: document.getElementById('raas-ov-scope-note').value.trim(),
                        service_title: document.getElementById('raas-ov-svc-title').value.trim(),
                        service_items: ovSvc,
                        faq_list: ovFaq
                    }
                }).then(function () {
                    location.reload();
                }).catch(function (err) {
                    window.raasMsg(err.message, false);
                });
            };

            window.raasEditPlan = function (plan) {
                document.getElementById('raas-plan-id').value = plan.id;
                document.getElementById('raas-plan-name').value = plan.name || '';
                document.getElementById('raas-plan-code').value = plan.plan_code || '';
                document.getElementById('raas-plan-unit').value = plan.period_unit || 'day';
                document.getElementById('raas-plan-base-price').value = plan.base_price_yuan || '';
                document.getElementById('raas-plan-min-days').value = plan.min_days || 1;
                document.getElementById('raas-plan-max-days').value = plan.max_days || 365;
                document.getElementById('raas-plan-deposit').value = plan.deposit_yuan || '';
                document.getElementById('raas-plan-overdue').value = plan.overdue_daily_yuan || '';
                document.getElementById('raas-plan-deposit-mode').value = plan.deposit_mode || 'full';
                document.getElementById('raas-plan-buyout').value = plan.buyout_price_yuan || '0';
                document.getElementById('raas-plan-enabled').checked = !!plan.enabled;
                document.getElementById('raas-plan-form-title').textContent = '编辑租赁阶梯方案 #' + plan.id;
                document.getElementById('raas-plan-cancel-edit').classList.remove('hidden');
            };

            window.raasResetPlanForm = function () {
                document.getElementById('raas-plan-id').value = '';
                document.getElementById('raas-plan-name').value = '';
                document.getElementById('raas-plan-code').value = '';
                document.getElementById('raas-plan-unit').value = 'day';
                document.getElementById('raas-plan-base-price').value = '';
                document.getElementById('raas-plan-min-days').value = 3;
                document.getElementById('raas-plan-max-days').value = 90;
                document.getElementById('raas-plan-deposit').value = '';
                document.getElementById('raas-plan-overdue').value = '';
                document.getElementById('raas-plan-enabled').checked = true;
                document.getElementById('raas-plan-form-title').textContent = '新增租赁阶梯方案';
                document.getElementById('raas-plan-cancel-edit').classList.add('hidden');
            };

            window.raasSavePlan = function () {
                var name = document.getElementById('raas-plan-name').value.trim();
                var base = document.getElementById('raas-plan-base-price').value.trim();
                if (!name) { window.raasMsg('请填写租赁方案名称。', false); return; }
                if (base === '') { window.raasMsg('请填写基准单期租金。', false); return; }

                var planId = document.getElementById('raas-plan-id').value.trim();
                var dep = document.getElementById('raas-plan-deposit').value.trim();
                var over = document.getElementById('raas-plan-overdue').value.trim();
                var buyout = document.getElementById('raas-plan-buyout').value.trim();

                window.raasRequest(window.__raasPlanStoreUrl, 'POST', {
                    plan_id: planId ? Number(planId) : null,
                    name: name,
                    plan_code: document.getElementById('raas-plan-code').value.trim() || null,
                    period_unit: document.getElementById('raas-plan-unit').value,
                    min_days: Number(document.getElementById('raas-plan-min-days').value || 1),
                    max_days: Number(document.getElementById('raas-plan-max-days').value || 90),
                    base_price_yuan: Number(base),
                    deposit_mode: document.getElementById('raas-plan-deposit-mode').value || 'full',
                    deposit_yuan: dep === '' ? 0 : Number(dep),
                    overdue_daily_yuan: over === '' ? 0 : Number(over),
                    buyout_price_yuan: buyout === '' ? 0 : Number(buyout),
                    enabled: document.getElementById('raas-plan-enabled').checked
                }).then(function () {
                    location.reload();
                }).catch(function (err) {
                    window.raasMsg(err.message, false);
                });
            };

            window.raasTogglePlan = function (url) {
                window.raasRequest(url, 'POST', {})
                    .then(function () { location.reload(); })
                    .catch(function (err) { window.raasMsg(err.message, false); });
            };

            window.raasDeletePlan = function (url) {
                if (!window.confirm('确认删除该租赁阶梯方案？')) return;
                window.raasRequest(url, 'DELETE', {})
                    .then(function () { location.reload(); })
                    .catch(function (err) { window.raasMsg(err.message, false); });
            };
        </script>
    @endpush
@endif
