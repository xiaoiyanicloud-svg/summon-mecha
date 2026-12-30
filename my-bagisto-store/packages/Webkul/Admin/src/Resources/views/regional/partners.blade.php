<div data-partners v-pre>
    <button type="button" class="text-blue-600" data-partner-open>@lang('admin::regional.partners')</button>
    <dialog class="sm-partners" aria-labelledby="partner-title">
        <div class="pd-heading">
            <div>
                <strong id="partner-title">@lang('admin::regional.partners')</strong>
                <small>@lang('admin::regional.partner_intro')</small>
            </div>
            <select aria-label="@lang('admin::regional.market')" data-partner-market>
                @foreach ($partnerDesk as $item)
                    <option value="{{ $item['market'] }}">{{ trans('admin::regional.'.$item['region']) }} · {{ $item['market'] }}</option>
                @endforeach
            </select>
            <button type="button" data-partner-close>@lang('admin::regional.close')</button>
        </div>
        <div class="pd-columns">
            <div class="pd-directory">
                <form data-partner-find>
                    <input type="search" name="q" maxlength="100" autocomplete="off"
                        aria-label="@lang('admin::regional.partner_search')" placeholder="@lang('admin::regional.partner_search')">
                    <button>@lang('admin::regional.query')</button>
                </form>
                <button class="pd-primary" type="button" data-partner-create hidden>@lang('admin::regional.partner_create')</button>
                <div data-partner-list></div>
                <button type="button" data-partner-next hidden>@lang('admin::regional.partner_more')</button>
            </div>
            <div class="pd-sheet" data-partner-details></div>
        </div>
        <div role="status" aria-live="polite" data-partner-notice></div>
    </dialog>
</div>

@push('scripts')
    <style>
        dialog.sm-partners {
            --line:#dbe3ed;--panel:#fff;--text:#182c47;--muted:#526782;--accent:#1758cf;--soft:#f4f7fb;
            background:var(--panel);color:var(--text);font-size:14px;line-height:1.55;text-align:start;
            position:fixed;inset:0;margin:auto;width:min(1120px,95vw);height:min(820px,91dvh);max-height:94dvh;
            border:1px solid var(--line);border-radius:14px;white-space:normal;overflow:hidden;
            overflow-wrap:anywhere;box-shadow:0 18px 72px #0b1d3933
        }
        .dark dialog.sm-partners {--line:#334760;--panel:#101e31;--text:#edf3ff;--muted:#afbed5;--accent:#95bcff;--soft:#182c45}
        dialog.sm-partners[open] {display:flex;flex-direction:column}
        .sm-partners::backdrop {background:#11284680}
        .sm-partners .pd-heading {display:flex;gap:12px;align-items:center;padding:16px 20px;border-bottom:1px solid var(--line)}
        .sm-partners .pd-heading div {flex:1}
        .sm-partners strong {font-size:19px;line-height:1.4}
        .sm-partners small {display:block;font-size:13px;color:var(--muted);margin-top:3px}
        .sm-partners .pd-columns {display:grid;grid-template-columns:minmax(275px,30%) minmax(0,1fr);flex:1;min-height:0}
        .sm-partners .pd-directory,.sm-partners .pd-sheet {overflow:auto;padding:18px;overscroll-behavior:contain}
        .sm-partners .pd-directory {border-inline-end:1px solid var(--line);background:var(--soft)}
        .sm-partners [data-partner-find] {display:flex;gap:6px}
        .sm-partners [data-partner-find] input {flex:1;min-width:0}
        .sm-partners :is(button,select,input,textarea) {background:var(--panel);color:inherit;border:1px solid var(--line);padding:8px 11px;border-radius:7px;max-width:100%}
        .sm-partners button:hover,.sm-partners button[aria-current=true] {border-color:var(--accent);color:var(--accent)}
        .sm-partners .pd-primary {background:#1758cf;color:white;border-color:#1758cf}
        .sm-partners .pd-primary:hover {background:#1345a7;color:white}
        .sm-partners [data-partner-list] button {display:block;text-align:start;width:100%;font-weight:600;line-height:1.5;margin-top:9px}
        .sm-partners [data-partner-create],.sm-partners [data-partner-next] {width:100%;margin-top:10px}
        .sm-partners [data-partner-list] small {font-weight:400}
        .sm-partners .pd-sheet h3 {font-size:16px;font-weight:600;margin:18px 0 7px}
        .sm-partners .pd-sheet form {display:grid;gap:12px;padding-top:14px}
        .sm-partners .pd-sheet label {display:grid;gap:5px}
        .sm-partners .pd-sheet input,.sm-partners .pd-sheet textarea {font-family:inherit;width:100%;min-width:0}
        .sm-partners .pd-sheet button {justify-self:start;margin-top:7px}
        .sm-partners .pd-card {padding:12px 14px;border:1px solid var(--line);border-radius:9px;margin:8px 0}
        .sm-partners .pd-card b {display:block}
        .sm-partners .pd-badge {background:var(--soft);padding:3px 9px;border-radius:6px;color:var(--accent);display:inline-block;margin-inline-start:10px}
        .sm-partners .pd-warn {color:#ab3c10;background:#fff1e6}
        .sm-partners [data-partner-notice] {border-top:1px solid var(--line);padding:9px 20px;min-height:42px;color:var(--muted)}
        .sm-partners [data-partner-notice][data-error] {color:#a52d13;background:#fff2ed}
        @media(max-width:740px) {
            .sm-partners .pd-heading {flex-wrap:wrap;gap:8px;padding:10px}
            .sm-partners .pd-heading div {flex-basis:100%}
            .sm-partners .pd-columns {grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(120px,31%) minmax(0,1fr)}
            .sm-partners .pd-directory,.sm-partners .pd-sheet {padding:12px}
        }
    </style>
    <script>
        window.addEventListener('load', () => setTimeout(() => {
            const box = document.querySelector('[data-partners]');
            if (!box) return;
            const desks = @json($partnerDesk);
            const scope = @json($scope);
            const root = @json(route('admin.regional.partners.index'));
            const token = @json(csrf_token());
            const t = @json(trans('admin::regional'));
            const find = key => box.querySelector('[data-partner-'+key+']');
            const dialog = box.querySelector('dialog');
            const pane = find('details'), list = find('list'), notice = find('notice');
            const select = find('market'), filter = find('find'), more = find('next');
            let desk = desks[0], turn = 0, cursor, query, busy = false, selected;
            const add = (parent,tag,label,style) => {
                const el = document.createElement(tag);
                if (label !== undefined) el.textContent = label;
                if (style) el.className = style;
                parent.append(el);
                return el;
            };
            const show = (text='',error=false) => {
                notice.textContent = text;
                notice.toggleAttribute('data-error',error);
            };
            const reset = () => {
                list.replaceChildren();
                pane.replaceChildren();
                more.hidden = true;
                find('create').hidden = true;
                delete dialog.dataset.unsaved;
                cursor = selected = null;
            };
            const allow = () => !busy && (!dialog.dataset.unsaved || window.confirm(t.discard));
            const call = async (path,method='GET',body,key) => {
                const headers = {'Accept':'application/json','X-Admin-Market':desk.market,'X-Admin-Scope':scope};
                if (body) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-TOKEN':token,'Idempotency-Key':key});
                const response = await fetch(root+path,{method,headers,cache:'no-store',redirect:'error',
                    body:body?JSON.stringify(body):undefined});
                const value = await response.json().catch(()=>null);
                if (!response.ok || !value?.data || response.headers.get('X-Admin-Scope')!==scope || value.meta?.market!==desk.market) {
                    throw new Error(value?.error?.code || 'REGION_UNAVAILABLE');
                }
                return value.data;
            };
            async function run(work) {
                if (busy) return;
                const id = ++turn;
                busy = true;
                select.disabled = true;
                show(t.loading);
                try {
                    await work(id);
                } catch (error) {
                    if (id!==turn) return;
                    if (['ACTION_DENIED','NOT_FOUND','FEATURE_DISABLED','REGION_UNAVAILABLE'].includes(error.message)) reset();
                    show(t[error.message] || t.failure,true);
                } finally {
                    if (id===turn) {busy=false;select.disabled=false}
                }
            }
            const action = (form,title,method,path,collect,confirmText) => {
                const submit = add(form,'button',title,'pd-primary');
                submit.type='submit';
                let prior, key;
                form.addEventListener('submit',e=>{
                    e.preventDefault();
                    if (busy) return;
                    const body=collect();
                    if (!window.confirm(confirmText || (body.decision==='pause'?t.partner_stop:t.partner_confirm))) return;
                    const encoded=JSON.stringify(body);
                    if (prior!==encoded) {prior=encoded;key=crypto.randomUUID()}
                    run(async id=>{
                        const result=await call(path,method,body,key);
                        if (turn!==id) return;
                        delete dialog.dataset.unsaved;
                        await browse(id,false,result.ref);
                        if (turn===id) show(t.saved);
                    });
                });
            };
            const field = (form,name,title,tag='input') => {
                const label=add(form,'label',title);
                const input=add(label,tag);
                input.name=name;
                input.required=true;
                if (tag!=='select') {
                    input.autocomplete='off';
                    input.maxLength=name.endsWith('_ref')?36:200;
                    if (name.endsWith('_ref')) input.minLength=36;
                }
                return input;
            };
            const formIn = parent => {
                const form=add(parent,'form');
                form.addEventListener('input',()=>{dialog.dataset.unsaved='true'});
                return form;
            };
            function create() {
                if (!allow()) return;
                pane.replaceChildren();
                pane.scrollTop=0;
                delete dialog.dataset.unsaved;
                show();
                add(pane,'strong',t.partner_create);
                const form=formIn(pane);
                const name=field(form,'display_name',t.partner_name);
                const entity=field(form,'legal_ref',t.partner_legal);
                const contact=field(form,'contact_ref',t.partner_contact);
                action(form,t.partner_create,'POST','',()=>({legal_ref:entity.value.trim(),contact_ref:contact.value.trim(),
                    display_name:name.value.trim(),market:desk.market,type:desk.region==='CN'?'merchant':'provider'}));
            }
            function coverage(card,c,city,staff,parts,limit) {
                add(card,'b',[city,t[c.flow],t['partner_'+c.mode]].join(' · '));
                add(card,'small',t.model_ref+'  '+c.scope_key);
                add(card,'small',t.partner_utc+'  '+c.valid_from+' → '+c.valid_to);
                add(card,'div',[t.partner_units+' '+limit,t.partner_staff+' '+staff,t.partner_parts+' '+parts].join('   ·   '));
            }
            function render(item,append=false) {
                const suffix='/'+item.ref;
                if (!append) {
                    delete dialog.dataset.unsaved;
                    pane.replaceChildren();
                    pane.scrollTop=0;
                    selected=item.ref;
                    for (const b of list.children) b.setAttribute('aria-current',String(b.dataset.ref===selected));
                    add(pane,'strong',item.display_name);
                    add(pane,'span',t['partner_'+item.status],'pd-badge'+(item.status==='paused'?' pd-warn':''));
                    add(pane,'small',item.ref+' · '+t.row_version+' '+item.version);
                    add(pane,'small',t.partner_request+'  '+item.application_ref);
                    if (item.agreement_ref) add(pane,'small',t.partner_agreement+'  '+item.agreement_ref+' · '+item.expires_at);
                    if (!desk.register) add(pane,'small',t.partner_no_create);
                    const choices=item.status==='approved'?['pause']:item.status==='pending'
                        ?(desk.register?['approve','reject']:['reject']):item.status==='paused'&&desk.register?['approve']:[];
                    if (desk.review && choices.length) {
                        const review=formIn(pane);
                        const decision=field(review,'decision',t.partner_decision,'select');
                        for (const option of choices) add(decision,'option',t['partner_'+option]).value=option;
                        const evidence=field(review,'evidence_ref',t.partner_record);
                        const reason=field(review,'reason',t.reason,'textarea');
                        action(review,t.save,'POST',suffix+'/review',()=>({version:item.version,decision:decision.value,
                            evidence_ref:evidence.value.trim(),reason:reason.value.trim()}));
                    }
                    if (item.proposals.length) add(pane,'h3',t.partner_candidates);
                    for (const {city,input} of item.proposals) {
                        const card=add(pane,'div',undefined,'pd-card');
                        coverage(card,input,city,input.limits.staff_refs.length,input.limits.parts_refs.length,input.limits.max_units);
                        add(card,'small',t.partner_record+'  '+input.evidence_ref);
                        const details=add(card,'details');
                        add(details,'summary',t.partner_staff+' / '+t.partner_parts);
                        add(details,'small',t.partner_staff+'  '+input.limits.staff_refs.join(' · '));
                        add(details,'small',t.partner_parts+'  '+(input.limits.parts_refs.join(' · ')||'—'));
                        action(add(card,'form'),t.partner_allow,'PUT',suffix+'/capabilities',()=>({...input,version:item.version}));
                    }
                    add(pane,'h3',t.partner_coverage+' · '+item.coverage.length);
                    for (const c of item.coverage) {
                        const card=add(pane,'div',undefined,'pd-card');
                        coverage(card,c,c.city,c.staff,c.parts,c.max_units);
                        add(card,'span',c.eligible?t.partner_valid:t.partner_blocked+' · '+(t[c.reason] || t.inactive),
                            'pd-badge'+(c.eligible?'':' pd-warn'));
                    }
                    add(pane,'h3',t.partner_contracts+' · '+t.partner_review+' '+item.review_count);
                }
                for (const line of item.obligations) {
                    const row=add(pane,'div',line.ref,'pd-card');
                    add(row,'span',line.review_at?t.partner_review:t.partner_ongoing,'pd-badge'+(line.review_at?' pd-warn':''));
                }
                if (item.next_cursor) {
                    const button=add(pane,'button',t.partner_more);
                    button.onclick=()=>run(async id=>{
                        const next=await call(suffix+'?cursor='+encodeURIComponent(item.next_cursor));
                        if (turn!==id) return;
                        if (next.version!==item.version) {pane.replaceChildren();throw new Error('VERSION_CONFLICT')}
                        button.remove();
                        render(next,true);
                        show();
                    });
                }
            }
            async function detail(id,ref) {
                const item=await call('/'+ref);
                if (turn!==id) return;
                render(item);
                show();
            }
            async function browse(id,append=false,ref=null) {
                if (!append) {
                    reset();
                    query=filter.elements.q.value.trim();
                }
                const params=new URLSearchParams({limit:'20',q:query});
                if (append) params.set('cursor',cursor);
                const data=await call('?'+params);
                if (id!==turn) return;
                find('create').hidden=!desk.create;
                for (const item of data.items) {
                    const button=add(list,'button',item.display_name);
                    button.type='button';
                    button.dataset.ref=item.ref;
                    add(button,'small',t['partner_'+item.status]+' · '+item.ref.slice(0,8));
                    button.onclick=()=>{if(allow())run(n=>detail(n,item.ref))};
                }
                cursor=data.next_cursor;
                more.hidden=!cursor;
                if (ref) await detail(id,ref);
                else show(list.childElementCount?'':t.empty);
            }
            find('create').onclick=create;
            find('open').onclick=()=>{dialog.showModal();run(id=>browse(id))};
            find('close').onclick=()=>{if(allow())dialog.close()};
            more.onclick=()=>run(id=>browse(id,true));
            select.onchange=()=>{
                if (!allow()) {select.value=desk.market;return}
                desk=desks[select.selectedIndex];
                filter.reset();
                run(id=>browse(id));
            };
            filter.onsubmit=e=>{e.preventDefault();if(allow())run(id=>browse(id))};
            dialog.addEventListener('cancel',e=>{if(!allow())e.preventDefault()});
            dialog.addEventListener('close',()=>{turn++;busy=false;select.disabled=false;reset();filter.reset();show()});
            const verify=async ()=>{
                if (busy || !dialog.open || document.hidden) return;
                const id=turn;
                try {await call('?limit=1')} catch(error) {
                    if (id===turn) {turn++;reset();show(t[error.message] || t.failure,true)}
                }
            };
            document.addEventListener('visibilitychange',verify);
            window.addEventListener('pagehide',()=>{turn++;reset();dialog.close()});
            window.addEventListener('pageshow',verify);
            setInterval(verify,30000);
        },0));
    </script>
@endpush
