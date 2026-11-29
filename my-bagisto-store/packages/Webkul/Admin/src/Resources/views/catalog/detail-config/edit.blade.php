<x-admin::layouts>
    <x-slot:title>详情保障与 FAQ 配置</x-slot:title>

    @php
        $canEdit = bouncer()->hasPermission('catalog.detail-config.edit');
        $modeMeta = [
            'rent'      => ['name' => '整机租赁（rent）', 'hint' => '租售页切至「租用」子模式时展示的服务与保障条款'],
            'buy'       => ['name' => '整机购买（buy）', 'hint' => '租售页切至「购买」子模式时展示的服务与保障条款'],
            'accessory' => ['name' => '机器人配件（accessory）', 'hint' => '配件详情弹层展示的配送与质保条款'],
        ];
    @endphp

    <div class="flex items-center justify-between gap-4 max-sm:flex-wrap">
        <div>
            <p class="py-1 text-xl font-bold text-gray-800 dark:text-white">商品详情保障横幅、服务条款与 FAQ 配置</p>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                统一管理买家端商品详情页（标题与价格下方区域）的平台保障横幅图、三类业务服务保障抽屉及常见问题，保存后前台实时生效；特殊商品还可在对应「商品编辑」页单独覆盖。
            </p>
        </div>

        @if ($canEdit)
            <div class="flex items-center gap-2.5">
                <form method="POST" action="{{ route('admin.catalog.detail-config.reset') }}" onsubmit="return confirm('确认恢复系统默认的保障横幅、服务条款与 FAQ 文案吗？');">
                    @csrf
                    <button type="submit" class="secondary-button">恢复默认配置</button>
                </form>

                <button type="submit" form="detail-config-main-form" class="primary-button">
                    保存全局配置
                </button>
            </div>
        @endif
    </div>

    <form
        id="detail-config-main-form"
        method="POST"
        action="{{ route('admin.catalog.detail-config.update') }}"
        enctype="multipart/form-data"
        class="mt-5 flex flex-col gap-4"
    >
        @csrf
        <input type="hidden" name="faq_present" value="1">

        {{-- 一、保障横幅与通用说明 --}}
        <div class="box-shadow rounded bg-white p-5 dark:bg-gray-900">
            <div class="mb-4 flex items-center justify-between border-b border-gray-100 pb-3 dark:border-gray-800">
                <div>
                    <p class="text-base font-semibold text-gray-800 dark:text-white">一、保障横幅图与通用范围说明</p>
                    <p class="mt-0.5 text-xs text-gray-500">用于详情页「参数卡」与「服务/详情/FAQ」之间的横幅位（租赁与购买模式展示）</p>
                </div>
                <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-gray-700 dark:text-gray-200">
                    <input
                        type="checkbox"
                        name="guarantee_banner_enabled"
                        value="1"
                        @checked($config['guarantee_banner_enabled'] ?? true)
                        @disabled(! $canEdit)
                    >
                    启用保障横幅图
                </label>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div class="flex flex-col gap-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">保障横幅图片地址（支持站内路径如 `/static/baoxian.webp` 或 HTTPS 地址）</span>
                        <input
                            type="text"
                            name="guarantee_banner_url"
                            maxlength="500"
                            value="{{ old('guarantee_banner_url', $config['guarantee_banner_url'] ?? '') }}"
                            @disabled(! $canEdit)
                            class="w-full rounded border border-gray-300 px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">或直接上传新横幅图（WebP / PNG / JPG，≤ 4MB，上传后自动覆盖上方地址）</span>
                        <input
                            type="file"
                            name="banner_file"
                            accept=".webp,.png,.jpg,.jpeg,image/webp,image/png,image/jpeg"
                            @disabled(! $canEdit)
                            class="w-full rounded border border-gray-300 px-3 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >
                    </label>

                    <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                        <input type="checkbox" name="reset_banner" value="1" @disabled(! $canEdit)>
                        重置回默认静态横幅（<code>{{ $defaults['guarantee_banner_url'] }}</code>）
                    </label>
                </div>

                <div class="flex flex-col gap-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">保障抽屉底部「保障范围」说明文案</span>
                        <input
                            type="text"
                            name="guarantee_scope_note"
                            maxlength="200"
                            value="{{ old('guarantee_scope_note', $config['guarantee_scope_note'] ?? '') }}"
                            placeholder="留空则不显示底部范围补充说明"
                            @disabled(! $canEdit)
                            class="w-full rounded border border-gray-300 px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">官方自营配件专属保障标题（配件勾选「官方自营」时替换默认配件保障标题）</span>
                        <input
                            type="text"
                            name="official_accessory_title"
                            maxlength="80"
                            value="{{ old('official_accessory_title', $config['official_accessory_title'] ?? '') }}"
                            @disabled(! $canEdit)
                            class="w-full rounded border border-gray-300 px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >
                    </label>

                    <div class="rounded border border-dashed border-gray-200 bg-gray-50 p-2.5 text-xs text-gray-500 dark:border-gray-700 dark:bg-gray-800/60">
                        当前生效图片地址：<code class="text-gray-700 dark:text-gray-200">{{ $config['guarantee_banner_url'] ?? '—' }}</code>
                    </div>
                </div>
            </div>
        </div>

        {{-- 二、三类业务服务保障条款 --}}
        <div class="box-shadow rounded bg-white p-5 dark:bg-gray-900">
            <div class="mb-4 border-b border-gray-100 pb-3 dark:border-gray-800">
                <p class="text-base font-semibold text-gray-800 dark:text-white">二、分类服务与保障抽屉条款</p>
                <p class="mt-0.5 text-xs text-gray-500">第一条用于详情页「服务」行摘要预览，点击「保障详情」展开全部条目</p>
            </div>

            <div class="grid gap-4 lg:grid-cols-3">
                @foreach ($modeMeta as $modeKey => $meta)
                    @php
                        $modeData = $config['service_configs'][$modeKey] ?? ['title' => '', 'items' => []];
                        $modeItems = is_array($modeData['items'] ?? null) ? $modeData['items'] : [];
                    @endphp
                    <div class="rounded border border-gray-200 p-4 dark:border-gray-700" data-service-mode="{{ $modeKey }}">
                        <div class="mb-2">
                            <p class="text-sm font-semibold text-gray-800 dark:text-white">{{ $meta['name'] }}</p>
                            <p class="text-[11px] text-gray-500">{{ $meta['hint'] }}</p>
                        </div>

                        <label class="mb-3 block">
                            <span class="mb-1 block text-xs text-gray-600 dark:text-gray-300">保障弹窗标题</span>
                            <input
                                type="text"
                                name="service_configs[{{ $modeKey }}][title]"
                                maxlength="80"
                                value="{{ $modeData['title'] ?? '' }}"
                                @disabled(! $canEdit)
                                class="w-full rounded border border-gray-300 px-2.5 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                            >
                        </label>

                        <div class="space-y-2" id="svc-items-{{ $modeKey }}">
                            @foreach ($modeItems as $idx => $item)
                                <div class="flex items-start gap-1.5 svc-item-row">
                                    <input
                                        type="text"
                                        name="service_configs[{{ $modeKey }}][items][{{ $idx }}][label]"
                                        value="{{ $item['label'] ?? '' }}"
                                        maxlength="24"
                                        placeholder="标签(如 交付)"
                                        @disabled(! $canEdit)
                                        class="w-24 shrink-0 rounded border border-gray-300 px-2 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                                    >
                                    <input
                                        type="text"
                                        name="service_configs[{{ $modeKey }}][items][{{ $idx }}][value]"
                                        value="{{ $item['value'] ?? '' }}"
                                        maxlength="160"
                                        placeholder="条款说明内容"
                                        @disabled(! $canEdit)
                                        class="min-w-0 flex-1 rounded border border-gray-300 px-2 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                                    >
                                    @if ($canEdit)
                                        <button
                                            type="button"
                                            onclick="detailCfgRemoveRow(this)"
                                            class="px-1.5 py-1 text-xs text-red-600 hover:underline"
                                        >删</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        @if ($canEdit)
                            <button
                                type="button"
                                onclick="detailCfgAddServiceItem('{{ $modeKey }}')"
                                class="mt-3 text-xs font-medium text-blue-600 hover:underline"
                            >+ 新增保障条目</button>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>

        {{-- 三、常见问题 FAQ 列表 --}}
        <div class="box-shadow rounded bg-white p-5 dark:bg-gray-900">
            <div class="mb-4 flex items-center justify-between border-b border-gray-100 pb-3 dark:border-gray-800">
                <div>
                    <p class="text-base font-semibold text-gray-800 dark:text-white">三、详情页常见问题（FAQ）</p>
                    <p class="mt-0.5 text-xs text-gray-500">展示在商品详情正文下方的折叠问答区；最多支持 20 条，若删除全部条目则前台自动隐藏 FAQ 区块</p>
                </div>
                @if ($canEdit)
                    <button type="button" onclick="detailCfgAddFaq()" class="secondary-button">
                        + 新增问答
                    </button>
                @endif
            </div>

            <div class="space-y-3" id="detail-faq-list">
                @forelse (($config['faq_list'] ?? []) as $fIdx => $faq)
                    <div class="rounded border border-gray-200 p-3 dark:border-gray-700 faq-item-row">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <span class="text-xs font-semibold text-gray-500 faq-index-label">Q{{ $fIdx + 1 }}</span>
                            @if ($canEdit)
                                <div class="flex items-center gap-2 text-xs">
                                    <button type="button" onclick="detailCfgMoveFaq(this, -1)" class="text-gray-600 hover:underline dark:text-gray-300">上移</button>
                                    <button type="button" onclick="detailCfgMoveFaq(this, 1)" class="text-gray-600 hover:underline dark:text-gray-300">下移</button>
                                    <button type="button" onclick="detailCfgRemoveFaq(this)" class="text-red-600 hover:underline">删除</button>
                                </div>
                            @endif
                        </div>
                        <input
                            type="text"
                            data-field="q"
                            name="faq_list[{{ $fIdx }}][q]"
                            value="{{ $faq['q'] ?? '' }}"
                            maxlength="120"
                            placeholder="问题标题，例如：如何租用或批量下单？"
                            @disabled(! $canEdit)
                            class="mb-2 w-full rounded border border-gray-300 px-3 py-1.5 text-xs font-medium dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >
                        <textarea
                            rows="2"
                            data-field="a"
                            name="faq_list[{{ $fIdx }}][a]"
                            maxlength="600"
                            placeholder="回答内容"
                            @disabled(! $canEdit)
                            class="w-full rounded border border-gray-300 px-3 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"
                        >{{ $faq['a'] ?? '' }}</textarea>
                    </div>
                @empty
                    <p id="detail-faq-empty" class="py-4 text-center text-xs text-gray-400">当前未配置任何 FAQ，点击右上角「+ 新增问答」添加。</p>
                @endforelse
            </div>

            @if ($canEdit)
                <div class="mt-4 flex justify-end border-t border-gray-100 pt-4 dark:border-gray-800">
                    <button type="submit" class="primary-button">保存全局配置</button>
                </div>
            @endif
        </div>
    </form>

    @push('scripts')
        <script>
            window.__svcSeq = 100;

            window.detailCfgRemoveRow = function (btn) {
                var row = btn.closest('.svc-item-row');
                if (row) row.remove();
            };

            window.detailCfgAddServiceItem = function (mode) {
                var box = document.getElementById('svc-items-' + mode);
                if (!box) return;
                if (box.querySelectorAll('.svc-item-row').length >= 10) {
                    alert('每个分类最多配置 10 条保障说明。');
                    return;
                }
                var idx = ++window.__svcSeq;
                var div = document.createElement('div');
                div.className = 'flex items-start gap-1.5 svc-item-row';
                div.innerHTML =
                    '<input type="text" name="service_configs[' + mode + '][items][' + idx + '][label]" maxlength="24" placeholder="标签(如 质保)" class="w-24 shrink-0 rounded border border-gray-300 px-2 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<input type="text" name="service_configs[' + mode + '][items][' + idx + '][value]" maxlength="160" placeholder="条款说明内容" class="min-w-0 flex-1 rounded border border-gray-300 px-2 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<button type="button" onclick="detailCfgRemoveRow(this)" class="px-1.5 py-1 text-xs text-red-600 hover:underline">删</button>';
                box.appendChild(div);
            };

            window.detailCfgReindexFaq = function () {
                var list = document.getElementById('detail-faq-list');
                if (!list) return;
                var rows = list.querySelectorAll('.faq-item-row');
                rows.forEach(function (row, idx) {
                    var label = row.querySelector('.faq-index-label');
                    if (label) label.textContent = 'Q' + (idx + 1);
                    var qInput = row.querySelector('[data-field="q"]');
                    var aInput = row.querySelector('[data-field="a"]');
                    if (qInput) qInput.name = 'faq_list[' + idx + '][q]';
                    if (aInput) aInput.name = 'faq_list[' + idx + '][a]';
                });
            };

            window.detailCfgAddFaq = function () {
                var list = document.getElementById('detail-faq-list');
                if (!list) return;
                if (list.querySelectorAll('.faq-item-row').length >= 20) {
                    alert('最多支持配置 20 条常见问题。');
                    return;
                }
                var emptyHint = document.getElementById('detail-faq-empty');
                if (emptyHint) emptyHint.remove();

                var div = document.createElement('div');
                div.className = 'rounded border border-gray-200 p-3 dark:border-gray-700 faq-item-row';
                div.innerHTML =
                    '<div class="mb-2 flex items-center justify-between gap-2">' +
                        '<span class="text-xs font-semibold text-gray-500 faq-index-label">Q</span>' +
                        '<div class="flex items-center gap-2 text-xs">' +
                            '<button type="button" onclick="detailCfgMoveFaq(this, -1)" class="text-gray-600 hover:underline dark:text-gray-300">上移</button>' +
                            '<button type="button" onclick="detailCfgMoveFaq(this, 1)" class="text-gray-600 hover:underline dark:text-gray-300">下移</button>' +
                            '<button type="button" onclick="detailCfgRemoveFaq(this)" class="text-red-600 hover:underline">删除</button>' +
                        '</div>' +
                    '</div>' +
                    '<input type="text" data-field="q" maxlength="120" placeholder="问题标题" class="mb-2 w-full rounded border border-gray-300 px-3 py-1.5 text-xs font-medium dark:border-gray-700 dark:bg-gray-800 dark:text-white">' +
                    '<textarea rows="2" data-field="a" maxlength="600" placeholder="回答内容" class="w-full rounded border border-gray-300 px-3 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-white"></textarea>';
                list.appendChild(div);
                window.detailCfgReindexFaq();
            };

            window.detailCfgRemoveFaq = function (btn) {
                var row = btn.closest('.faq-item-row');
                if (row) row.remove();
                window.detailCfgReindexFaq();
            };

            window.detailCfgMoveFaq = function (btn, dir) {
                var row = btn.closest('.faq-item-row');
                if (!row || !row.parentNode) return;
                if (dir < 0 && row.previousElementSibling && row.previousElementSibling.classList.contains('faq-item-row')) {
                    row.parentNode.insertBefore(row, row.previousElementSibling);
                } else if (dir > 0 && row.nextElementSibling && row.nextElementSibling.classList.contains('faq-item-row')) {
                    row.parentNode.insertBefore(row.nextElementSibling, row);
                }
                window.detailCfgReindexFaq();
            };
        </script>
    @endpush
</x-admin::layouts>
