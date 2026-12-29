<div v-pre data-region-transfer style="max-width:100%;overflow-wrap:anywhere">
    @foreach ($destinations['markets'] as [$destination, $code])
        <button type="button" class="text-blue-600" style="padding:6px 0;text-align:start"
            data-transfer-zone="{{ $destination }}" data-transfer-market="{{ $code }}">
            @lang('admin::regional.go_to') {{ trans('admin::regional.'.$destination) }} · {{ $code }}
            <span aria-hidden="true">↗</span>
        </button>
    @endforeach
    <small data-transfer-feedback role="status" style="display:block;max-width:235px">@lang('admin::regional.popup_note')</small>
</div>
@once
    @push('scripts')
        <script>
            window.addEventListener('load', () => setTimeout(() => {
                const panel = document.querySelector('[data-region-transfer]');
                if (!panel) return;
                const targets = panel.querySelectorAll('[data-transfer-zone]');
                const status = panel.querySelector('[data-transfer-feedback]');
                const endpoint = @json(route('admin.regional.switch'));
                const fingerprint = @json($scope);
                const destination = @json($destinations);
                const note = status.textContent;
                const changed = new Set();
                const onEdit = e => {
                    if (e.target.closest('dialog, [data-region-transfer], [data-navigate]')) return;
                    if (e.target.matches('input:not([type=hidden]),textarea,select') || e.target.isContentEditable) {
                        changed.add(e.target);
                    }
                };
                document.addEventListener('input', onEdit, true);
                document.addEventListener('change', onEdit, true);
                panel.addEventListener('click', async event => {
                    const button = event.target.closest('[data-transfer-zone]');
                    if (!button || button.disabled) return;
                    if ((Array.from(changed).some(el => el.isConnected) || document.querySelector('[data-unsaved="true"]'))
                        && !confirm(@json(trans('admin::regional.no_carry')))) return;
                    targets.forEach(b => b.disabled = true);
                    let tab;
                    try {
                        tab = window.open('about:blank', '_blank');
                        if (!tab) throw new Error();
                        tab.opener = null;
                        const doc = tab.document;
                        const meta = doc.createElement('meta');
                        meta.name = 'referrer';
                        meta.content = 'strict-origin';
                        doc.head.append(meta);
                        doc.body.textContent = @json(trans('admin::regional.loading'));
                        const response = await fetch(endpoint, {
                            method:'POST', cache:'no-store', credentials:'same-origin', redirect:'error',
                            headers:{'Content-Type':'application/json', Accept:'application/json',
                                'X-CSRF-TOKEN':@json(csrf_token()), 'X-Admin-Scope':fingerprint,
                                'X-Admin-Market':destination.source},
                            signal:AbortSignal.timeout(10000),
                            body:JSON.stringify({target_market:button.dataset.transferMarket,
                                target_region:button.dataset.transferZone, return_key:'dashboard', version:destination.version})
                        });
                        if (!response.ok || response.headers.get('X-Admin-Scope') !== fingerprint) throw new Error();
                        const {data} = await response.json();
                        if (!data || data.method !== 'POST' || data.action !== destination.action
                            || data.fields.return_key !== 'dashboard' || tab.closed || tab.document !== doc) throw new Error();
                        const form = doc.createElement('form');
                        form.method = 'post';
                        form.action = destination.action;
                        form.autocomplete = 'off';
                        for (const key of ['ticket','state','return_key']) {
                            const field = doc.createElement('input');
                            field.type = 'hidden';
                            field.name = key;
                            field.value = data.fields[key];
                            if (key !== 'return_key' && !/^[a-f0-9]{64}$/.test(field.value)) throw new Error();
                            form.append(field);
                        }
                        doc.body.append(form);
                        form.submit();
                        form.remove();
                        status.textContent = note;
                    } catch {
                        tab?.close();
                        status.textContent = @json(trans('admin::regional.popup_error'));
                    } finally {
                        targets.forEach(b => b.disabled = false);
                    }
                });
            }, 0));
        </script>
    @endpush
@endonce
