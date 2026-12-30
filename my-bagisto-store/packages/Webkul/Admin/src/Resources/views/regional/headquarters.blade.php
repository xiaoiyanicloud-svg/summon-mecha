@php($hq = \Webkul\Shop\Services\Pc\Reporting\Headquarters::panel(request(), $hqMarket))
@if ($hq)
    <div id="sm-hq" data-business-work>
        <button type="button" data-hq-open class="secondary-button">@lang('admin::regional.hq_summary')</button>
        <dialog aria-labelledby="sm-hq-title" style="width:min(1120px,96vw);max-height:88vh;overflow:auto;margin:auto;padding:22px;border-radius:12px;color:inherit"
            class="bg-white dark:bg-gray-900">
            <button type="button" data-hq-close class="secondary-button float-right">@lang('admin::regional.close')</button>
            <h2 id="sm-hq-title" class="text-xl font-bold">@lang('admin::regional.hq_summary')</h2>
            <p class="my-4">@lang('admin::regional.hq_basis')</p>
            <form style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
                @foreach (['from','to','region','market','currency','metric','definition_version'] as $key)
                    <label style="display:grid;gap:4px">
                        {{ trans('admin::regional.'.(['region' => 'hq_area', 'market' => 'market', 'definition_version' => 'hq_version'][$key] ?? 'hq_'.$key)) }}
                        @if (in_array($key, ['from','to'], true))
                            <input class="rounded border p-2 dark:bg-gray-900" name="{{ $key }}" type="date" required>
                        @else
                            <select class="rounded border p-2 dark:bg-gray-900" name="{{ $key }}"><option value="">@lang('admin::regional.hq_all')</option></select>
                        @endif
                    </label>
                @endforeach
                <button type="submit" class="primary-button">@lang('admin::regional.hq_filter')</button>
            </form>
            <p class="my-4" role="status"></p>
            <div style="overflow:auto;max-height:56vh">
                <table style="width:100%;white-space:nowrap;border-spacing:12px;border-collapse:separate;text-align:start">
                    <thead><tr>
                        @foreach (['hq_day','hq_area','market','hq_metric','hq_currency','hq_value','hq_version','hq_revision','hq_as_of'] as $key)
                            <th scope="col">{{ trans('admin::regional.'.$key) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </dialog>
    </div>
    @push('scripts')
    <script>
    (() => {
        const cfg = @json($hq), labels = @json(trans('admin::regional'));
        const root = document.getElementById('sm-hq'), get = s => root.querySelector(s);
        const dialog = get('dialog'), form = get('form'), info = get('[role=status]'), body = get('tbody');
        const fields = form.elements;
        for (const key of ['region', 'market', 'currency', 'metric', 'definition_version']) {
            const choices = new Set(cfg.options.flatMap(v => key === 'metric' ? v.metrics : [v[key]]));
            for (const code of choices) fields.namedItem(key).add(new Option(key === 'metric' ? labels['hq_' + code] : code, code));
        }
        let active, expiry;
        const clear = () => {
            active?.abort(); clearTimeout(expiry); active = null;
            body.replaceChildren(); info.textContent = '';
        };
        const format = row => {
            if (row.missing || row.value == null) return '—';
            const digits = row.value.replace(/^-/, '').padStart(row.exponent + 1, '0');
            const pivot = digits.length - row.exponent;
            return (row.value.startsWith('-') ? '−' : '') + BigInt(digits.slice(0, pivot)).toLocaleString()
                + (row.exponent ? '.' + digits.slice(pivot) : '');
        };
        form.onsubmit = async event => {
            event.preventDefault(); clear();
            const auth = active = new AbortController();
            const query = new URLSearchParams();
            for (const [k,v] of new FormData(form)) if (v) query.set(k, v);
            try {
                const r = await fetch(cfg.endpoint + '?' + query, { headers: { Accept: 'application/json',
                    'X-Admin-Market': cfg.market, 'X-Admin-Scope': cfg.scope }, cache: 'no-store', redirect: 'error', signal: auth.signal });
                const packet = await r.json();
                if (auth !== active || !dialog.open) return;
                if (!r.ok || packet.meta?.market !== cfg.market || r.headers.get('X-Admin-Scope') !== cfg.scope) throw new Error();
                const fragment = document.createDocumentFragment();
                info.textContent = packet.data.complete ? labels.hq_current : labels.hq_partial;
                for (const item of packet.data.items) {
                    const tr = document.createElement('tr');
                    const status = item.offline ? labels.hq_offline : item.missing ? labels.hq_missing : item.stale ? labels.hq_stale : '';
                    for (const val of [item.day + ' · ' + item.timezone, item.region, item.market, labels['hq_' + item.metric],
                        item.currency_key === 'NONE' ? '—' : item.currency_key, format(item), item.definition_version,
                        item.revision ?? '—', [item.as_of, status].filter(Boolean).join(' · ')]) {
                        const td = document.createElement('td');
                        td.textContent = val; tr.append(td);
                    }
                    fragment.append(tr);
                }
                body.replaceChildren(fragment);
                expiry = setTimeout(() => { if (dialog.open && active === auth) form.requestSubmit(); }, 30000);
            } catch {
                if (active === auth) { clear(); info.textContent = labels.pc_read_failed; }
            }
        };
        get('[data-hq-open]').onclick = () => {
            fields.namedItem('from').value = fields.namedItem('to').value = new Date().toISOString().slice(0,10);
            dialog.showModal(); form.requestSubmit();
        };
        get('[data-hq-close]').onclick = () => dialog.close();
        form.oninput = clear;
        dialog.onclose = () => { clear(); form.reset(); };
        window.addEventListener('pagehide', () => dialog.close());
        document.addEventListener('visibilitychange', () => { if (document.hidden) dialog.close(); });
    })();
    </script>
    @endpush
@endif
