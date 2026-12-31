@php
    $staff = request()->attributes->get(\Webkul\Admin\Services\Regional\AdminAccess::class)
        ?? \Webkul\Admin\Services\Regional\AdminAccess::current(request());
    $allowed = static fn ($action, $gate) => \Webkul\Admin\Services\Regional\BusinessScope::visible($staff, $market, $action, $gate);
@endphp
@if ($allowed($panel['permission'], $panel['read']))
    @php
        $panel['forms'] = array_values(array_filter($panel['forms'] ?? [], static fn ($f) => $allowed($f['permission'], $f['gate'] ?? $panel['write'])));
        $panel['endpoint'] = route('admin.regional.'.$panel['route']);
        $panel['identity'] = 'desk-'.str_replace('.', '-', $panel['route']).'-'.$market;
    @endphp
    <div data-business-work id="{{ $panel['identity'] }}">
        <button type="button" class="text-blue-600" data-open>{{ trans('admin::regional.'.$panel['title']) }}</button>
        <dialog aria-label="{{ trans('admin::regional.'.$panel['title']) }}">
            <header>
                <strong>{{ trans('admin::regional.'.$panel['title']) }} · {{ $market }}</strong>
                <button type="button" data-close>@lang('admin::regional.close')</button>
            </header>
            <form data-desk-filter></form>
            <div role="status" data-status></div>
            <div data-list></div>
            <button type="button" data-more hidden>@lang('admin::regional.next')</button>
            <section data-forms></section>
            <section data-detail></section>
        </dialog>
    </div>
    @push('scripts')
        <script>
        // 布局在 load 时挂载 Vue，随后再给实际显示的弹窗绑定事件。
        window.addEventListener('load', () => setTimeout(() => {
            const spec = @json($panel), labels = @json(trans('admin::regional'));
            const scope = @json($scope), market = @json($market), csrf = @json(csrf_token());
            const root = document.getElementById(spec.identity), find = s => root.querySelector(s);
            const dialog = find('dialog'), list = find('[data-list]'), info = find('[data-status]'), detail = find('[data-detail]');
            const filter = find('[data-desk-filter]'), more = find('[data-more]'), forms = find('[data-forms]');
            const text = key => labels['desk_' + key] || labels[key] || String(key).replaceAll('_', ' ');
            const node = (name, s) => {
                const elem = document.createElement(name);
                if (s != null) elem.textContent = s;
                return elem;
            };
            const button = (s, run) => {
                const b = node('button', s); b.type = 'button'; b.onclick = run; return b;
            };
            let cursor, seq = 0, auth;
            function invalidate() {
                seq++; more.hidden = true; cursor = null;
                list.replaceChildren(); detail.replaceChildren(); forms.replaceChildren();
                info.textContent = '';
            }
            async function call(path, body, key, method = 'POST') {
                const headers = { Accept: 'application/json', 'X-Admin-Scope': scope, 'X-Admin-Market': market };
                if (body) Object.assign(headers, { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Idempotency-Key': key });
                const response = await fetch(spec.endpoint + path, { method: body ? method : 'GET', headers, redirect: 'error',
                    cache: 'no-store', body: body ? JSON.stringify(body) : undefined, signal: auth.signal });
                const result = await response.json();
                if (!response.ok || response.headers.get('X-Admin-Scope') !== scope || result.meta?.market !== market) {
                    throw Object.assign(new Error(), { status: response.status });
                }
                return result.data;
            }
            function failure(id, err) {
                if (id !== seq || !dialog.open) return;
                if ([401, 403, 404].includes(err.status)) invalidate();
                info.textContent = err.status === 409 ? text('conflict') : err.status === 422 ? text('invalid') : labels.pc_read_failed;
            }
            function control(form, config, row) {
                if (typeof config === 'string') config = { name: config };
                const { name, type, options, required, when } = config;
                if (when && !Object.entries(when).every(([k, v]) => row?.[k] === v)) return;
                const label = node('label', text(config.label || name) + ' ');
                const input = node(options ? 'select' : type === 'area' ? 'textarea' : 'input');
                if (options) {
                    if (!required) input.add(new Option('—', ''));
                    for (const v of options) input.add(new Option(text(v), v));
                } else if (input.tagName === 'INPUT') {
                    input.type = type || 'text';
                    if (type === 'number') { input.min = config.min ?? 0; input.step = '1'; }
                }
                input.name = name; input.autocomplete = 'off';
                input.required = !!required; input.maxLength = config.max || (type === 'area' ? 1600 : 160);
                if (config.initial && row?.[config.initial] != null) input.value = row[config.initial];
                label.append(input); form.append(label);
            }
            function data(form) {
                const record = {};
                for (const [k, value] of new FormData(form)) {
                    const input = form.elements.namedItem(k);
                    if (value.trim()) record[k] = input.type === 'number' ? Number(value) : value.trim();
                }
                return record;
            }
            function describe(record) {
                const dl = node('dl'); dl.style.cssText = 'display:grid;grid-template-columns:minmax(6em,auto) minmax(0,1fr);gap:.4rem .8rem;overflow-wrap:anywhere;margin:1rem 0';
                for (const [key, value] of Object.entries(record)) {
                    if (value == null || value === '' || Array.isArray(value) && !value.length) continue;
                    const dd = node('dd');
                    if (typeof value === 'object') dd.append(describe(value));
                    else dd.textContent = String(value);
                    dl.append(node('dt', /^\d+$/.test(key) ? String(Number(key) + 1) : text(key)), dd);
                }
                return dl;
            }
            function commands(container, row) {
                for (const def of spec.forms) {
                    if (!!row !== !def.create || def.when && !Object.entries(def.when).every(([k, vals]) => vals.includes(row?.[k]))) continue;
                    const form = node('form'), submit = node('button', text(def.title));
                    if (def.notice) form.append(node('p', text(def.notice)));
                    for (const field of def.fields) control(form, field, row);
                    form.append(submit); container.append(form);
                    let key;
                    form.oninput = () => { if (!submit.disabled) key = null; };
                    form.onsubmit = async event => {
                        event.preventDefault();
                        if (submit.disabled || !dialog.open || !form.isConnected) return;
                        const body = data(form);
                        if (row && !def.unversioned) body.version = row.version;
                        if (def.payload) Object.assign(body, def.payload);
                        for (const [target, source] of Object.entries(def.copy || {})) body[target] = row[source];
                        for (const field of def.fields) {
                            if (!field.parse || !body[field.name]) continue;
                            try {
                                const raw = body[field.name];
                                if (field.parse === 'json') body[field.name] = JSON.parse(raw);
                                else if (field.parse === 'list') body[field.name] = raw.split(',').map(s => s.trim()).filter(Boolean);
                                else if (field.parse === 'boolean') body[field.name] = raw === 'true';
                            } catch { info.textContent = text('invalid'); return; }
                        }
                        let suffix = def.suffix || '';
                        if (suffix.includes('{task}')) {
                            if (!/^[a-f0-9-]{36}$/.test(body.task_ref) || !Number.isSafeInteger(body.task_version)) return;
                            suffix = suffix.replace('{task}', encodeURIComponent(body.task_ref));
                            body.version = body.task_version;
                            delete body.task_version;
                            delete body.task_ref;
                        }
                        const path = (row && !def.fixed ? '/' + encodeURIComponent(row.ref) : '') + suffix;
                        if (def.confirm && !window.confirm(text(def.title) + ' · ' + market + ' · ' + (row?.ref || ''))) return;
                        key ||= crypto.randomUUID();
                        const id = ++seq;
                        const inputs = Array.from(form.elements);
                        inputs.forEach(input => { input.disabled = true; });
                        info.textContent = text('pending');
                        try {
                            const ack = await call(path, body, key, def.method);
                            if (id !== seq || !dialog.open) return;
                            form.reset(); key = null;
                            await load(null, false, ack.ref || row?.ref);
                        } catch (err) { failure(id, err); }
                        finally { inputs.forEach(input => { input.disabled = false; }); }
                    };
                }
            }
            async function openItem(item) {
                const id = ++seq;
                detail.replaceChildren(); info.textContent = text('pending');
                try {
                    const row = spec.inline ? item : await call('/' + encodeURIComponent(item.ref) + (spec.detailSuffix || ''));
                    if (id !== seq || !dialog.open) return;
                    info.textContent = '';
                    detail.append(describe(row));
                    commands(detail, row);
                    detail.scrollIntoView({ block: 'nearest' });
                } catch (err) { failure(id, err); }
            }
            async function load(next, append = false, selected) {
                if (!append) { invalidate(); commands(forms, null); }
                const id = ++seq, query = new URLSearchParams(data(filter));
                if (next) query.set('cursor', next);
                more.hidden = true; info.textContent = text('pending');
                try {
                    const page = await call('?' + query);
                    if (id !== seq || !dialog.open) return;
                    info.textContent = page.items.length ? '' : labels.pc_no_results;
                    for (const row of page.items) {
                        const title = spec.columns.map(k => row[k]).filter(v => v != null && v !== '').join(' · ');
                        list.append(button(title, () => openItem(row)));
                    }
                    cursor = page.next_cursor; more.hidden = !cursor;
                    if (selected) {
                        const row = page.items.find(v => v.ref === selected);
                        if (row) await openItem(row);
                    }
                } catch (err) { failure(id, err); }
            }
            for (const f of spec.filters || []) control(filter, f);
            filter.append(node('button', labels.query));
            filter.onsubmit = event => { event.preventDefault(); load(); };
            more.onclick = () => load(cursor, true);
            find('[data-open]').onclick = () => { auth = new AbortController(); dialog.showModal(); load(); };
            find('[data-close]').onclick = () => dialog.close();
            dialog.onclose = () => { auth?.abort(); invalidate(); filter.reset(); };
            window.addEventListener('pagehide', () => dialog.close());
            const parent = root.closest('[data-current]');
            if (parent) new MutationObserver(() => {
                if (parent.hidden) dialog.close();
            }).observe(parent, { attributes: true, attributeFilter: ['hidden'] });
        }, 0), { once: true });
        </script>
    @endpush
@endif
