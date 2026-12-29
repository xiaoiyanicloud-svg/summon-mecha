<script>
    // 等待原后台在 load 中完成 Vue 挂载，再绑定表格和会话事件。
    window.addEventListener('load', () => setTimeout(() => {
        const root = document.querySelector('[data-workspace]');
        const current = root.querySelector('[data-current]');
        const form = current.querySelector('[data-filter]');
        const tableKey = @json($tableKey);
        const scope = @json($scope);
        const home = @json(route('admin.regional.home'));
        const endpoint = @json(route('admin.regional.contexts'));
        const selectors = Array.from(current.querySelectorAll('[data-navigate]'));
        const theme = current.querySelector('[data-theme]');
        const initial = selectors.map(input => input.value);
        root.dataset.ready = '1';
        let applied = 'all';
        let generation = 0;
        let stale = false;
        let navigating = false;
        let timer;

        function renderFilter(value) {
            applied = ['on', 'off'].includes(value) ? value : 'all';
            form.elements.enabled.value = applied;
            current.querySelectorAll('[data-setting]').forEach(row => {
                row.hidden = applied !== 'all' && applied !== row.dataset.setting;
            });
            current.querySelector('[data-empty]').hidden = !!current.querySelector('[data-setting]:not([hidden])');
        }
        root.addEventListener('regional-policy', event => {
            if (stale || navigating || !form || !event.detail) return;
            const { key, version, enabled } = event.detail;
            const row = Array.from(current.querySelectorAll('[data-policy-key]')).find(el => el.dataset.policyKey === key);
            if (!row || typeof enabled !== 'boolean' || !Number.isSafeInteger(version)) return;
            const cell = row.querySelector('[data-policy-version]');
            if (Number(cell.textContent) > version) return;
            cell.textContent = version;
            row.dataset.setting = enabled ? 'on' : 'off';
            const badge = row.querySelector('.badge');
            badge.classList.toggle('enabled', enabled);
            badge.textContent = enabled ? @json(trans('admin::regional.on')) : @json(trans('admin::regional.off'));
            renderFilter(applied);
        });
        function dirty() {
            return !navigating && (form && form.elements.enabled.value !== applied
                || current.querySelector('[data-unsaved="true"]'));
        }
        function discard() {
            return !dirty() || window.confirm(@json(trans('admin::regional.discard')));
        }
        function forget() {
            try { sessionStorage.removeItem(tableKey); } catch {}
        }
        function expire() {
            clearInterval(timer);
            stale = true;
            generation++;
            forget();
            current.replaceChildren();
            root.querySelector('[data-stale]').hidden = false;
        }
        async function valid() {
            if (stale || document.hidden) return false;
            const id = ++generation;
            try {
                const response = await fetch(endpoint, {
                    cache: 'no-store', credentials: 'same-origin', redirect: 'error',
                    headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(7000)
                });
                if (generation !== id) return false;
                if (response.ok && response.headers.get('X-Admin-Scope') === scope) {
                    current.hidden = false;
                    return true;
                }
            } catch {}
            if (generation === id) expire();
            return false;
        }
        if (form) {
            let previous = 'all';
            try { previous = sessionStorage.getItem(tableKey); } catch {}
            renderFilter(previous);
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (!await valid()) return;
                renderFilter(form.elements.enabled.value);
                try { sessionStorage.setItem(tableKey, applied); } catch {}
            });
        }
        selectors.forEach((selector, i) => selector.addEventListener('change', async () => {
            const value = selector.value;
            selector.value = initial[i];
            if (!discard() || !await valid()) return;
            const next = new URL(home);
            selectors.forEach((item, j) => next.searchParams.set(item.dataset.navigate, i === j ? value : initial[j]));
            navigating = true;
            location.assign(next);
        }));
        current.querySelectorAll('a').forEach(link => link.addEventListener('click', async event => {
            event.preventDefault();
            if (!discard() || !await valid()) return;
            navigating = true;
            location.assign(link.href);
        }));
        current.querySelector('[data-logout]').addEventListener('submit', event => {
            if (!discard()) return event.preventDefault();
            navigating = true;
            forget();
        });
        const updateTheme = () => {
            theme.firstElementChild.className = (document.documentElement.classList.contains('dark')
                ? 'icon-light' : 'icon-dark') + ' text-xl';
        };
        theme.addEventListener('click', () => {
            const active = document.documentElement.classList.toggle('dark');
            try { sessionStorage.setItem('regional.theme', active ? 'dark' : 'light'); } catch {}
            updateTheme();
        });
        try { document.documentElement.classList.toggle('dark', sessionStorage.getItem('regional.theme') === 'dark'); } catch {}
        updateTheme();
        const conceal = () => { generation++; current.hidden = true; };
        window.addEventListener('beforeunload', event => {
            if (dirty()) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        window.addEventListener('pagehide', conceal);
        window.addEventListener('pageshow', event => {
            if (event.persisted) { navigating = false; valid(); }
        });
        document.addEventListener('visibilitychange', () => document.hidden ? conceal() : valid());
        timer = setInterval(valid, 30000);
    }, 0));
</script>
