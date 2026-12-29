<div data-admin-grants v-pre style="margin:6px 0">
    <button type="button" data-open-grants class="text-blue-600">@lang('admin::regional.grants')</button>
    <dialog class="staff-grants" aria-label="@lang('admin::regional.grants')">
        <div class="staff-tools">
            <strong>@lang('admin::regional.grants')</strong>
            <button type="button" data-close>@lang('admin::regional.close')</button>
        </div>
        <label>
            @lang('admin::regional.market')
            <select data-grant-market>
                @foreach ($manage as [$zone, $code])
                    <option value="{{ $zone }}/{{ $code }}">{{ trans('admin::regional.'.$zone) }} · {{ $code }}</option>
                @endforeach
            </select>
        </label>
        <p role="status" aria-live="polite"></p>
        <div data-grant-list></div>
        <div class="staff-tools">
            <button type="button" data-reset>@lang('admin::regional.prev') · 1</button>
            <button type="button" data-next hidden>@lang('admin::regional.next')</button>
        </div>
    </dialog>
</div>
@once
    {{-- 国内顶栏在 head 后构建。放到布局末尾的栈，确保对话框样式随脚本加载。 --}}
    @push('scripts')
        <style>
            dialog.staff-grants { width:min(800px,94vw);max-height:85vh;border:1px solid #cbd5e1;border-radius:12px;margin:auto;
                padding:24px;overflow:auto;background:#fff;color:#17233c;line-height:1.6;font-size:14px;text-align:start;white-space:normal;box-shadow:0 25px 72px #08205340 }
            .staff-grants > .staff-tools:first-child strong { font-size:20px }
            .staff-grants > label { display:flex;gap:12px;align-items:center;flex-wrap:wrap }
            .staff-grants [data-grant-list] { display:grid;gap:14px }
            .staff-grants [data-grant-list] strong { display:block;font:600 13px/1.8 ui-monospace,monospace }
            .staff-grants fieldset > div { color:#485875;font-size:13px;margin:4px 0 }
            .staff-grants .staff-options { display:flex;gap:8px;flex-wrap:wrap;padding:6px 0 }
            .staff-grants .staff-options span { background:#e6edfc;color:#194488;padding:4px 10px;border-radius:6px }
            .staff-grants .staff-options input { width:15px;height:15px;accent-color:#165dff }
            .staff-grants::backdrop { background:#051a3d70 }
            .staff-grants .staff-tools { display:flex;align-items:center;gap:10px;flex-wrap:wrap;justify-content:space-between }
            .staff-grants :is(select,button) { padding:6px 10px;border:1px solid #cbd5e1;margin:6px 0;border-radius:6px;background:white;color:#16335b }
            .staff-grants button:disabled { opacity:.5 }
            .staff-grants fieldset { padding:14px;border:1px solid #d7e1ed;border-radius:10px;background:#f8faff;overflow-wrap:anywhere;min-width:0 }
            .staff-grants fieldset label { display:inline-flex;gap:6px;align-items:center;margin:3px 10px 3px 0 }
            .staff-grants [role=status] { color:#234caf;margin:10px 0 }
            .staff-grants .staff-save { background:#165dff;color:#fff;border-color:transparent }
        </style>
    @endpush
    @push('scripts')
        <script>
            window.addEventListener('load', () => setTimeout(() => {
                const root = document.querySelector('[data-admin-grants]');
                if (!root) return;
                const dialog = root.querySelector('dialog');
                const status = dialog.querySelector('[role=status]');
                const list = dialog.querySelector('[data-grant-list]');
                const select = dialog.querySelector('select');
                const next = dialog.querySelector('[data-next]');
                const first = dialog.querySelector('[data-reset]');
                const url = @json(route('admin.regional.grants.index'));
                const texts = @json(trans('admin::regional'));
                const scope = @json($scope);
                const reasons = @json(\Webkul\Admin\Services\Regional\AdminGrants::REASONS);
                const csrf = @json(csrf_token());
                let current = select.value;
                let cursor = null;
                let epoch = 0;
                let timer;
                let saving = false;

                function element(parent, tag, value) {
                    const node = document.createElement(tag);
                    if (value) node.textContent = value;
                    parent.append(node);
                    return node;
                }
                function discard() {
                    return !saving && (!root.querySelector('[data-unsaved="true"]') || confirm(texts.discard));
                }
                function clear() {
                    ++epoch;
                    list.replaceChildren();
                    clearInterval(timer);
                    next.hidden = first.hidden = true;
                }
                function close() {
                    clear();
                    dialog.close();
                }
                async function api(target, options = {}) {
                    const result = await fetch(target, {
                        credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(9000), ...options
                    });
                    if (result.status === 409) throw new Error('conflict');
                    if (!result.ok || result.headers.get('X-Admin-Scope') !== scope) throw new Error('access');
                    return (await result.json()).data;
                }
                const describe = action => texts.actions[action] || action;
                function render(grant, actions) {
                    const box = element(list, 'fieldset');
                    box.dataset.ref = grant.ref;
                    element(box, 'strong', texts.user + ' · ' + grant.subject);
                    element(box, 'div', texts[grant.status] + ' · ' + texts.row_version + ' ' + grant.version);
                    element(box, 'div', texts.valid + ' ' + grant.valid_from.slice(0, 19) + ' — ' + (grant.expires_at?.slice(0, 19) || texts.unlimited));
                    const options = element(box, 'div');
                    options.className = 'staff-options';
                    if (!grant.editable) {
                        grant.actions.forEach(action => {
                            element(options, 'span', describe(action)).title = action;
                        });
                        return;
                    }
                    for (const action of actions) {
                        const label = element(options, 'label');
                        label.title = action;
                        const check = element(label, 'input');
                        check.type = 'checkbox';
                        check.value = action;
                        check.checked = grant.actions.includes(action);
                        label.append(document.createTextNode(describe(action)));
                    }
                    const row = element(box, 'div');
                    row.className = 'staff-tools';
                    const reason = element(row, 'select');
                    reason.setAttribute('aria-label', texts.reason);
                    reason.add(new Option(texts.reason, ''));
                    reasons.forEach(name => reason.add(new Option(texts[name], name)));
                    const save = element(row, 'button', texts.save);
                    save.type = 'button';
                    save.className = 'staff-save';
                    save.disabled = true;
                    let key;
                    let selected;
                    box.addEventListener('change', () => {
                        key = null;
                        selected = Array.from(box.querySelectorAll('input:checked'), node => node.value).sort();
                        const changed = JSON.stringify(selected) !== JSON.stringify(grant.actions);
                        box.dataset.unsaved = String(changed || !!reason.value);
                        save.disabled = saving || !changed || !reason.value || (selected.length && !selected.includes('regional.enter'));
                    });
                    save.addEventListener('click', async () => {
                        if (saving || save.disabled) return;
                        if (list.querySelectorAll('[data-unsaved="true"]').length !== 1) {
                            status.textContent = texts.single;
                            return;
                        }
                        const message = [grant.subject, texts.before + '  ' + grant.actions.map(describe).join(', '),
                            texts.after + '  ' + (selected.map(describe).join(', ') || texts.revoke), texts[reason.value]].join('\n');
                        if (!window.confirm(message)) return;
                        const id = epoch;
                        saving = box.disabled = true;
                        key ||= crypto.randomUUID();
                        try {
                            await api(url + '/' + grant.ref, {
                                method: 'PUT', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf,
                                    'Idempotency-Key': key, 'Accept': 'application/json' },
                                body: JSON.stringify({ target_region: grant.target_region, market_scope: grant.market_scope,
                                    actions: selected, reason: reason.value, version: grant.version })
                            });
                            if (id === epoch) await load(null, texts.saved);
                        } catch (error) {
                            if (id === epoch) {
                                if (error.message === 'access') clear();
                                status.textContent = error.message === 'conflict' ? texts.conflict : texts.failure;
                            }
                        } finally { saving = box.disabled = false; }
                    });
                }
                async function load(after, message = '') {
                    clear();
                    const id = epoch;
                    const [region, market] = current.split('/');
                    const target = new URL(url);
                    target.searchParams.set('target_region', region);
                    target.searchParams.set('market', market);
                    if (after) target.searchParams.set('cursor', after);
                    status.textContent = texts.loading;
                    try {
                        const result = await api(target);
                        if (id !== epoch) return;
                        status.textContent = result.items.length ? message : texts.nothing;
                        cursor = result.next_cursor;
                        next.hidden = !cursor;
                        first.hidden = !after;
                        result.items.forEach(grant => render(grant, result.allowed_actions));
                        timer = setInterval(async () => {
                            try { await api(@json(route('admin.regional.contexts'))); }
                            catch { if (id === epoch) close(); }
                        }, 30000);
                    } catch {
                        if (id === epoch) status.textContent = texts.failure;
                    }
                }
                next.addEventListener('click', () => { if (discard()) load(cursor); });
                first.addEventListener('click', () => { if (discard()) load(null); });
                dialog.addEventListener('cancel', event => { event.preventDefault(); if (discard()) close(); });
                select.addEventListener('change', () => {
                    if (!discard()) { select.value = current; return; }
                    current = select.value;
                    load(null);
                });
                root.querySelector('[data-close]').addEventListener('click', () => { if (discard()) close(); });
                root.querySelector('[data-open-grants]').addEventListener('click', () => {
                    dialog.showModal();
                    load(null);
                });
                window.addEventListener('pagehide', close);
                document.addEventListener('visibilitychange', () => { if (document.hidden) close(); });
            }, 0));
        </script>
    @endpush
@endonce
