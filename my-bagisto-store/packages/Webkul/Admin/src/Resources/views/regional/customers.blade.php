@php
    $pcActor = request()->attributes->get(\Webkul\Admin\Services\Regional\AdminAccess::class)
        ?? \Webkul\Admin\Services\Regional\AdminAccess::current(request());
@endphp
@if (\Webkul\Admin\Services\Regional\BusinessScope::visible($pcActor, $market, 'customer.read', 'PC_ADMIN_CUSTOMER_MARKETS'))
    <div data-customer-work>
        <button type="button" class="text-blue-600" data-launch>@lang('admin::regional.pc_people')</button>
        <dialog aria-labelledby="pc-people-title">
            <h2 id="pc-people-title">@lang('admin::regional.pc_people') · {{ $market }}</h2>
            <form data-search>
                <input maxlength="100" type="search" aria-label="@lang('admin::regional.query')">
                <button type="submit">@lang('admin::regional.query')</button>
                <button type="button" data-close>@lang('admin::regional.close')</button>
            </form>
            <div aria-live="polite" data-list></div>
            <button type="button" data-more hidden>@lang('admin::regional.next')</button>
            <article data-detail></article>
        </dialog>
    </div>
    @push('scripts')
        <script>
            (() => {
                const root = document.querySelector('[data-customer-work]');
                const dialog = root.querySelector('dialog');
                const list = root.querySelector('[data-list]'), detail = root.querySelector('[data-detail]');
                const more = root.querySelector('[data-more]'), endpoint = @json(route('admin.regional.customers.index'));
                const scope = @json($scope), market = @json($market), labels = @json(trans('admin::regional'));
                let seq = 0, cursor, term = '';
                function clean() {
                    seq++;
                    list.replaceChildren(); detail.replaceChildren(); more.hidden = true;
                }
                async function load(ref, next) {
                    if (!ref) clean();
                    const id = ++seq;
                    const query = new URLSearchParams();
                    if (next) query.set('cursor', next);
                    if (!ref && term) query.set('q', term);
                    try {
                        const response = await fetch(endpoint + (ref ? '/' + ref : '?' + query), { cache: 'no-store',
                            headers: { Accept: 'application/json', 'X-Admin-Market': market, 'X-Admin-Scope': scope } });
                        const json = await response.json();
                        if (id !== seq || !dialog.open) return;
                        if (!response.ok || response.headers.get('X-Admin-Scope') !== scope || json.meta?.market !== market) throw new Error();
                        const data = json.data;
                        if (ref) {
                            detail.replaceChildren();
                            const name = document.createElement('strong');
                            name.textContent = data.display_name;
                            detail.append(name);
                            for (const [k, n] of Object.entries(data.counts)) {
                                const p = document.createElement('p');
                                p.textContent = labels['pc_count_' + k] + ' · ' + n;
                                detail.append(p);
                            }
                        } else {
                            for (const row of data.items) {
                                const b = document.createElement('button');
                                b.type = 'button';
                                b.textContent = [row.display_name, row.contacts.email, row.contacts.phone,
                                    labels['pc_user_' + row.status]].filter(Boolean).join(' · ');
                                b.onclick = () => load(row.ref);
                                list.append(b);
                            }
                            if (!data.items.length) list.textContent = labels.pc_no_results;
                            more.hidden = !(cursor = data.next_cursor);
                        }
                    } catch {
                        if (id === seq) { clean(); list.textContent = labels.pc_read_failed; }
                    }
                }
                root.querySelector('[data-launch]').onclick = () => { dialog.showModal(); load(); };
                root.querySelector('[data-close]').onclick = () => dialog.close();
                root.querySelector('form').onsubmit = event => {
                    event.preventDefault(); term = root.querySelector('input').value.trim(); load();
                };
                more.onclick = () => load(null, cursor);
                dialog.onclose = () => { clean(); root.querySelector('input').value = term = ''; };
                window.addEventListener('pagehide', () => dialog.close());
                new MutationObserver(() => {
                    if (root.closest('[hidden]')) dialog.close();
                }).observe(root.closest('[data-current]'), { attributes: true, attributeFilter: ['hidden'] });
            })();
        </script>
    @endpush
@endif
