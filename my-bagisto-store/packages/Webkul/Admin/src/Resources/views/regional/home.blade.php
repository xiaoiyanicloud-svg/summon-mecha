<x-admin::layouts>
    <x-slot:title>@lang('admin::regional.'.$region) · {{ $market }}</x-slot>
    @push('styles')
        <style>
            .sm-region { --line:var(--sm-border);--panel:white;--ink:#142847;--muted:#566882;color:var(--ink);font-size:14px }
            .dark .sm-region { --panel:#111a2c;--ink:#e5edff;--line:#304054;--muted:#adbbd0 }
            .sm-region [data-business-work] dialog,.sm-region [data-customer-work] dialog { margin:auto;background:var(--panel);color:var(--ink);width:min(900px,94vw);max-height:86vh;overflow:auto;border:1px solid var(--line);border-radius:14px;padding:24px }
            .sm-region dialog::backdrop { background:#0b173766 }
            .sm-region :is([data-business-work],[data-customer-work]) dialog :is(form,article) { display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:12px 0 }
            .sm-region :is([data-business-work],[data-customer-work]) :is(input,textarea) { background:var(--panel);color:inherit;padding:8px;border:1px solid var(--line);border-radius:8px;max-width:100% }
            .sm-region :is([data-business-work],[data-customer-work]) [data-list] { display:grid;overflow-wrap:anywhere }
            .sm-region :is([data-business-work],[data-customer-work]) [data-list] button { text-align:start;border-bottom:1px solid var(--line) }
            .sm-region [data-stale] { margin:20px auto;padding:24px;max-width:540px;background:var(--panel);border:1px solid var(--line);border-radius:10px }
            .sm-region [hidden] { display:none!important }
            .sm-region header, .sm-region nav, .sm-region section { background:var(--panel);border:1px solid var(--line) }
            .sm-region header,.sm-region .tools { display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:space-between }
            .sm-region header { padding:9px 20px }
            .sm-region img { height:36px;max-width:min(190px,43vw) }
            .sm-region label { display:inline-flex;gap:8px;align-items:center;max-width:100% }
            .sm-region select,.sm-region button,.sm-region a { color:inherit;border-radius:6px;padding:7px 10px }
            .sm-region select { border:1px solid var(--line);background:var(--panel);max-width:190px }
            .sm-region a:hover,.sm-region button:hover { background:#165dff12 }
            .sm-region .frame { display:grid;grid-template-columns:230px minmax(0,1fr);gap:20px;padding:20px }
            .sm-region nav,.sm-region section { padding:20px;border-radius:10px }
            .sm-region nav { padding:10px;align-self:start }
            .sm-region nav a { display:block }
            .sm-region [aria-current=page] { background:var(--sm-blue)!important;color:white }
            .sm-region h1 { font-size:20px;font-weight:600;overflow-wrap:anywhere }
            .sm-region p { color:var(--muted);margin:8px 0 20px }
            .sm-region table { width:100%;white-space:nowrap;text-align:left;margin-bottom:12px }
            .sm-region th,.sm-region td { border-bottom:1px solid var(--line);padding:13px 12px }
            .sm-region th { color:var(--muted);font-weight:500;background:#879ec712 }
            .sm-region .badge { padding:4px 9px;border-radius:6px;background:#879ec71a }
            .sm-region .enabled { background:#14b87d20;color:#057555 }
            .dark .sm-region .enabled { color:#63e6be }
            @media(max-width:900px) {
                .sm-region .frame { grid-template-columns:minmax(0,1fr);padding:10px;gap:10px }
                .sm-region header,.sm-region section { padding:14px }
                .sm-region .tools { gap:6px }
                .sm-region .tools label { flex-wrap:wrap }
                .sm-region nav { display:flex;flex-wrap:wrap }
            }
        </style>
    @endpush

    <div class="sm-region" data-workspace v-pre>
        <div data-stale hidden class="p-6" role="alert">
            @lang('admin::regional.expired')
            <a href="{{ route('admin.regional.login') }}">@lang('admin::regional.signin')</a>
        </div>
        <div data-current>
            <header class="sticky top-0">
                <div class="tools">
                    <img src="{{ bagisto_asset('images/logo.svg') }}" alt="SUMMON MECHA">
                    <strong>@lang('admin::regional.'.$region)</strong>
                    <label>
                        @lang('admin::regional.market')
                        <select data-navigate="market">
                            @foreach ($markets as $item)
                                <option value="{{ $item }}" @selected($item === $market)>{{ $item }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="tools">
                    <select data-navigate="lang" aria-label="@lang('admin::regional.language')">
                        @foreach (['zh_CN' => '简体中文', 'en' => 'English', 'ja' => '日本語'] as $code => $label)
                            <option value="{{ $code }}" @selected($code === $lang)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button type="button" aria-label="@lang('admin::regional.theme')" data-theme>
                        <i class="icon-dark text-xl" aria-hidden="true"></i>
                    </button>
                    @if ($destinations)
                        @include('admin::regional.switch')
                    @endif
                    @if ($manage)
                        @include('admin::regional.grants')
                    @endif
                    @include('admin::regional.headquarters', ['hqMarket' => $market])
                    @include('admin::regional.customers')
                    @include('admin::regional.migration-index-desk')
                    @include('admin::regional.service-reviews-desk')
                    @include('admin::regional.service-projects-desk')
                    @include('admin::regional.service-tickets-desk')
                    @include('admin::regional.skills-decisions-desk')
                    @include('admin::regional.scene-commitments-desk')
                    @include('admin::regional.scene-requests-desk')
                    @include('admin::regional.settlements-index-desk')
                    @include('admin::regional.fulfillments-index-desk')
                    @include('admin::regional.refunds-claims-desk')
                    @include('admin::regional.finance-cases-desk')
                    @include('admin::regional.finance-payments-desk')
                    @include('admin::regional.finance-accounts-desk')
                    @include('admin::regional.orders-index-desk')
                    @include('admin::regional.advisor-tools-desk')
                    @include('admin::regional.advisor-knowledge-desk')
                    @include('admin::regional.cooperations-index-desk')
                    @include('admin::regional.inquiries-index-desk')
                    @if ($listingDesk)
                        @include('admin::regional.listings')
                    @endif
                    @if ($partnerDesk)
                        @include('admin::regional.partners')
                    @endif
                    @if ($catalogDesk)
                        @include('admin::regional.masters')
                    @endif
                    @if ($controls)
                        @include('admin::regional.policies')
                    @endif
                    <form method="post" action="{{ route('admin.regional.logout') }}" data-logout>
                        @csrf
                        <button type="submit">@lang('admin::regional.signout')</button>
                    </form>
                </div>
            </header>
            <main class="frame">
                <nav aria-label="@lang('admin::regional.'.$region)">
                    @foreach ($modules as $item)
                        <a href="{{ route('admin.regional.home', ['market' => $market, 'module' => $item, 'lang' => $lang]) }}"
                            @if ($module === $item) aria-current="page" @endif>
                            @lang('admin::regional.'.$item)
                        </a>
                    @endforeach
                </nav>
                <section>
                    @if ($module === 'markets')
                        @include('admin::regional.markets')
                    @else
                        <p>@lang('admin::regional.none')</p>
                    @endif
                </section>
            </main>
        </div>
    </div>
    @push('scripts')
        @include('admin::regional.scope')
    @endpush
</x-admin::layouts>
