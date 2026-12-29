<div data-policy-controls v-pre>
    <button type="button" data-open-policies class="text-blue-600">@lang('admin::regional.controls')</button>
    <dialog class="staff-policy" aria-label="@lang('admin::regional.controls')">
        <header>
            <strong>@lang('admin::regional.controls')</strong>
            <button type="button" data-dismiss-policy>@lang('admin::regional.close')</button>
        </header>
        <label>
            @lang('admin::regional.scope')
            <select data-policy-scope>
                @foreach ($controls as [$operation, $zone, $code])
                    <option value="{{ $operation }}/{{ $zone }}/{{ $code }}">{{ trans('admin::regional.'.$operation) }} · {{ trans('admin::regional.'.$zone) }} · {{ $code }}</option>
                @endforeach
            </select>
        </label>
        <form data-query-audit hidden>
            <label>@lang('admin::regional.start_utc')<input type="date" required name="from"></label>
            <label>@lang('admin::regional.end_utc')<input type="date" required name="to"></label>
            <label>@lang('admin::regional.request_id')<input name="request_id" size="18" maxlength="36" autocomplete="off"></label>
            <button type="submit">@lang('admin::regional.query')</button>
            <small>@lang('admin::regional.audit_hint')</small>
            @if (! empty($canExport))
                <button type="button" data-export-start>@lang('admin::regional.export_results')</button>
                <button type="button" hidden data-export-download>@lang('admin::regional.download')</button>
                <small>@lang('admin::regional.export_limit')</small>
            @endif
        </form>
        <p data-policy-notice>@lang('admin::regional.notice')</p>
        <div role="status" aria-live="polite"></div>
        <div data-policy-items></div>
        <footer>
            <button type="button" data-policy-first>@lang('admin::regional.prev') · 1</button>
            <button type="button" data-policy-more>@lang('admin::regional.next')</button>
        </footer>
    </dialog>
</div>
@once
    @push('scripts')
        <style>
            dialog.staff-policy { width:min(880px,94vw);color:#172846;background:#fff;margin:auto;padding:22px;overflow:auto;
                max-height:86vh;border-radius:14px;border:1px solid #dbe3ef;white-space:normal;font-size:14px;line-height:1.6;text-align:start }
            dialog.staff-policy::backdrop { background:#05183785 }
            .staff-policy [hidden] { display:none!important }
            dialog.staff-policy :is(header,footer,fieldset,form,label) { display:flex;flex-wrap:wrap;gap:10px;align-items:center;
                justify-content:space-between;min-width:0;overflow-wrap:anywhere }
            dialog.staff-policy :is(header,footer) { border:0;padding:0;background:transparent }
            .staff-policy header strong { font-size:20px }
            .staff-policy fieldset { background:#f6f9fe;border:1px solid #d8e3f5;border-radius:8px;padding:14px;margin:9px 0 }
            .staff-policy fieldset div { flex:1 1 270px;min-width:0 }
            .staff-policy fieldset b,.staff-policy fieldset small,.staff-policy form small { display:block;width:100% }
            .staff-policy fieldset small, .staff-policy [data-policy-notice] { color:#425f85;font-size:13px }
            dialog.staff-policy :is(select,button,input) { margin:6px 0;padding:7px 10px;max-width:100%;border:1px solid #cad6e4;
                border-radius:7px;background:white;color:#153967;font:inherit }
            dialog.staff-policy [data-policy-save] { background:#155ce8;color:#fff;border:0 }
            dialog.staff-policy button:disabled { opacity:.5;cursor:default }
            dialog.staff-policy [role=status] { color:#1748a1;font-weight:600;margin:6px 0 }
            @media (max-width:560px) {
                dialog.staff-policy { padding:16px }
                dialog.staff-policy label { flex-wrap:wrap;max-width:100% }
                dialog.staff-policy fieldset { gap:4px }
            }
        </style>
        <script>
            window.addEventListener('load', () => setTimeout(() => {
                const root = document.querySelector('[data-policy-controls]');
                if (!root) return;
                const dialog = root.querySelector('dialog');
                const scope = root.querySelector('[data-policy-scope]');
                const status = root.querySelector('[role=status]');
                const list = root.querySelector('[data-policy-items]');
                const first = root.querySelector('[data-policy-first]');
                const more = root.querySelector('[data-policy-more]');
                const form = root.querySelector('[data-query-audit]');
                const notice = root.querySelector('[data-policy-notice]');
                const settings = @json(route('admin.regional.markets'));
                const audits = @json(route('admin.regional.audits'));
                const token = @json(csrf_token());
                const fingerprint = @json($scope);
                const t = @json(trans('admin::regional'));
                const label = k => typeof t[k] === 'string' ? t[k] : k;
                const display = b => b ? t.on : t.off;
                const selected = () => scope.value.split('/');
                let current = scope.value;
                let generation = 0;
                let pending = false;
                let cursor;
                let timer;

                function add(parent, tag, text) {
                    const el = document.createElement(tag);
                    if (text !== undefined) el.textContent = text;
                    parent.append(el);
                    return el;
                }
                @if (! empty($canExport))
                    const startExport = root.querySelector('[data-export-start]');
                    const download = root.querySelector('[data-export-download]');
                    const endpoint = @json(route('admin.regional.exports.create'));
                    const headers = {'X-Admin-Scope':fingerprint, 'X-Admin-Market':@json($market)};
                    let poll;
                    let file;
                    let exportVersion = 0;
                    function resetExport() {
                        ++exportVersion;
                        clearTimeout(poll);
                        file = null;
                        startExport.disabled = false;
                        download.hidden = true;
                        download.disabled = false;
                    }
                    function denied(id) {
                        if (id !== exportVersion) return;
                        clean();
                        status.textContent = t.export_failed;
                    }
                    async function observe(id, url) {
                        if (id !== exportVersion) return;
                        try {
                            const answer = await api(url, {headers});
                            if (id !== exportVersion) return;
                            if (answer.status === 'queued') {
                                poll = setTimeout(() => observe(id, url), 2500);
                            } else if (answer.status === 'ready') {
                                file = url + '/file';
                                status.textContent = '';
                                download.hidden = false;
                                startExport.disabled = false;
                            } else denied(id);
                        } catch { denied(id); }
                    }
                    startExport.addEventListener('click', async () => {
                        if (startExport.disabled || !form.reportValidity()) return;
                        resetExport();
                        const id = exportVersion;
                        startExport.disabled = true;
                        status.textContent = t.preparing;
                        try {
                            const input = Object.fromEntries(Array.from(new FormData(form)).filter(([, value]) => value));
                            const result = await api(endpoint, {method:'POST', headers:{...headers,
                                'X-CSRF-TOKEN':token, 'Content-Type':'application/json', 'Idempotency-Key':crypto.randomUUID()},
                                body:JSON.stringify(input)});
                            if (!/^[0-9a-f-]{36}$/.test(result.ref)) throw new Error();
                            observe(id, endpoint + '/' + result.ref);
                        } catch { denied(id); }
                    });
                    download.addEventListener('click', async () => {
                        if (!file || download.disabled) return;
                        const id = exportVersion;
                        download.disabled = true;
                        try {
                            const response = await fetch(file, {headers, cache:'no-store', redirect:'error', signal:AbortSignal.timeout(15000)});
                            if (!response.ok || response.headers.get('X-Admin-Scope') !== fingerprint
                                || !response.headers.get('Content-Type')?.startsWith('text/csv')) throw new Error();
                            const data = await response.blob();
                            if (id !== exportVersion) return;
                            const link = document.createElement('a');
                            link.href = URL.createObjectURL(data);
                            link.download = 'regional-audit.csv';
                            link.click();
                            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                        } catch { denied(id); }
                        finally { if (id === exportVersion) download.disabled = false; }
                    });
                    form.addEventListener('input', () => { resetExport(); status.textContent = ''; });
                @endif
                function clean() {
                    @if (! empty($canExport))
                        resetExport();
                    @endif
                    ++generation;
                    clearInterval(timer);
                    list.replaceChildren();
                    more.hidden = first.hidden = true;
                    status.textContent = '';
                    cursor = null;
                }
                function close() {
                    clean();
                    form.reset();
                    dialog.close();
                }
                function discard() {
                    return !pending && (!list.querySelector('[data-unsaved="true"]') || confirm(t.discard));
                }
                async function api(url, options = {}) {
                    const res = await fetch(url, { credentials:'same-origin', redirect:'error', cache:'no-store',
                        signal:AbortSignal.timeout(10000), ...options });
                    if (!res.ok || res.headers.get('X-Admin-Scope') !== fingerprint) {
                        throw new Error(res.status === 409 ? 'conflict' : 'denied');
                    }
                    return (await res.json()).data;
                }
                function auditRow(event) {
                    const row = add(list, 'fieldset');
                    const text = add(row, 'div');
                    add(text, 'b', (t.actions[event.action] || event.action) + ' · ' + label('state_' + event.result));
                    add(text, 'small', event.occurred_at + ' · ' + label(event.target) + (event.version ? ' · ' + t.row_version + ' ' + event.version : ''));
                    if (event.area_key) {
                        add(text, 'small', [event.area_key === '*' ? t.wide : event.area_key, label(event.flow), label(event.feature)].join(' · '));
                    }
                    if (event.after !== null) {
                        const states = event.enabled === null ? '' : ' · ' + display(event.previous_enabled) + ' → ' + display(event.enabled);
                        add(text, 'span', event.before + ' → ' + event.after + states);
                    }
                    if (event.reason) add(text, 'small', t.reason + '  ' +
                        (event.reason === 'suspension' && event.action === 'market.configure' ? t.policy_stop : label(event.reason)));
                    add(text, 'small', t.request_id + '  ' + event.request_id);
                }
                function policyRow(item) {
                    const row = add(list, 'fieldset');
                    row.dataset.area = item.area_key;
                    const text = add(row, 'div');
                    const title = [item.code, item.area_key === '*' ? t.wide : item.area_key, label(item.flow), label(item.feature)].join(' · ');
                    add(text, 'b', title);
                    add(text, 'span', display(item.enabled) + ' · ' + t.row_version + ' ' + item.row_version);
                    add(text, 'small', item.blocked ? label(item.blocked) : t.permitted);
                    if (!item.editable || (!item.enabled && !item.can_enable)) return;
                    const reason = add(row, 'select');
                    reason.setAttribute('aria-label', t.reason);
                    add(reason, 'option', t.reason).value = '';
                    for (const key of ['approval', 'suspension', 'supply_change', 'rollback']) {
                        add(reason, 'option', key === 'suspension' ? t.policy_stop : t[key]).value = key;
                    }
                    const save = add(row, 'button', item.enabled ? t.disable : t.enable);
                    save.type = 'button';
                    save.dataset.policySave = '';
                    save.disabled = true;
                    reason.addEventListener('change', () => {
                        row.dataset.unsaved = String(!!reason.value);
                        save.disabled = !reason.value;
                    });
                    save.addEventListener('click', async () => {
                        if (pending || !reason.value || selected()[2] !== item.code) return;
                        if (list.querySelectorAll('[data-unsaved="true"]').length !== 1) {
                            status.textContent = t.single;
                            return;
                        }
                        if (!confirm([t.policy_review, title, t.before + '  ' + display(item.enabled),
                            t.after + '  ' + display(!item.enabled), reason.selectedOptions[0].textContent].join('\n'))) return;
                        const id = generation;
                        pending = true;
                        save.disabled = reason.disabled = true;
                        try {
                            const written = await api(settings + '/' + item.ref + '/features', {
                                method:'PUT', headers:{ 'Content-Type':'application/json', 'X-CSRF-TOKEN':token,
                                    'X-Admin-Scope':fingerprint, 'X-Admin-Market':item.code, 'Idempotency-Key':crypto.randomUUID() },
                                body:JSON.stringify({area_key:item.area_key, flow:item.flow, feature:item.feature,
                                    enabled:!item.enabled, value:{schema:1}, version:item.row_version, reason:reason.value})
                            });
                            if (generation === id) {
                                row.dataset.unsaved = 'false';
                                const key = [item.code, item.area_key, item.flow, item.feature].join('/');
                                root.closest('[data-workspace]')?.dispatchEvent(new CustomEvent('regional-policy', {
                                    detail:{key, version:written.version, enabled:written.enabled}
                                }));
                                load(null, t.saved);
                            }
                        } catch (e) {
                            if (generation === id) load(null, e.message === 'conflict' ? t.conflict : t.recheck);
                        } finally { pending = false; }
                    });
                }
                async function load(after, message = '') {
                    clean();
                    const id = generation;
                    const [kind, region, market] = selected();
                    const audit = kind === 'audit';
                    const url = new URL(audit ? audits : settings);
                    form.hidden = !audit;
                    notice.hidden = audit;
                    url.searchParams.set('market', market);
                    if (audit) {
                        url.searchParams.set('target_region', region);
                        for (const [name, value] of new FormData(form)) if (value) url.searchParams.set(name, value);
                    }
                    if (after) url.searchParams.set(audit ? 'cursor' : 'page', after);
                    status.textContent = t.loading;
                    try {
                        const page = await api(url);
                        if (id !== generation) return;
                        status.textContent = page.items.length ? message : t.no_matches;
                        page.items.forEach(audit ? auditRow : policyRow);
                        cursor = page.next_cursor || page.next_page;
                        more.hidden = !cursor;
                        first.hidden = !after;
                        timer = setInterval(async () => {
                            try { await api(@json(route('admin.regional.contexts'))); }
                            catch { if (generation === id) close(); }
                        }, 30000);
                    } catch {
                        if (id === generation) status.textContent = t.failure;
                    }
                }
                function reset() {
                    form.reset();
                    const today = new Date().toISOString().slice(0,10);
                    form.elements.from.value = form.elements.to.value = today;
                    load(null);
                }
                root.querySelector('[data-open-policies]').addEventListener('click', () => { dialog.showModal(); reset(); });
                root.querySelector('[data-dismiss-policy]').addEventListener('click', () => { if (discard()) close(); });
                dialog.addEventListener('cancel', e => { e.preventDefault(); if (discard()) close(); });
                form.addEventListener('submit', e => { e.preventDefault(); load(null); });
                form.addEventListener('input', () => { more.hidden = true; });
                scope.addEventListener('change', () => {
                    if (!discard()) { scope.value = current; return; }
                    current = scope.value;
                    reset();
                });
                first.addEventListener('click', () => { if (discard()) load(null); });
                more.addEventListener('click', () => { if (discard()) load(cursor); });
                document.addEventListener('visibilitychange', () => { if (document.hidden) close(); });
                window.addEventListener('pagehide', close);
            }, 0));
        </script>
    @endpush
@endonce
