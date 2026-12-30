<div v-pre data-masters>
    <button type="button" class="text-blue-600" data-open-masters>@lang('admin::regional.masters')</button>
    <dialog class="sm-masters" aria-labelledby="technical-desk-title">
        <div class="md-top">
            <div>
                <strong id="technical-desk-title">@lang('admin::regional.masters')</strong>
                <small>{{ $catalogDesk['market'] }}</small>
            </div>
            <button type="button" data-dismiss-masters>@lang('admin::regional.close')</button>
        </div>
        <div class="md-body">
            <div class="md-catalog">
                <form data-master-filter>
                    <input type="search" name="q" maxlength="120" autocomplete="off" aria-label="@lang('admin::regional.lookup')" placeholder="@lang('admin::regional.lookup')">
                    <select name="source" aria-label="@lang('admin::regional.source')">
                        <option value="">@lang('admin::regional.source')</option>
                        @foreach (['registry', 'proposal', 'archive'] as $from)
                            <option value="{{ $from }}">{{ trans('admin::regional.'.$from) }}</option>
                        @endforeach
                    </select>
                    <select name="state" aria-label="@lang('admin::regional.filter')">
                        <option value="">@lang('admin::regional.all')</option>
                        @foreach (['pending', 'published', 'withdrawn', 'frozen'] as $status)
                            <option value="{{ $status }}">{{ trans('admin::regional.state_'.$status) }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="md-primary">@lang('admin::regional.query')</button>
                </form>
                <div data-master-list></div>
                <button type="button" hidden data-master-next>@lang('admin::regional.next')</button>
            </div>
            <div class="md-detail">
                <small>@lang('admin::regional.local_notice')</small>
                <div data-master-details></div>
            </div>
        </div>
        <div role="status" aria-live="polite" data-master-notice></div>
    </dialog>
</div>
@push('scripts')
    <style>
        dialog.sm-masters {
            --edge:#dce3ed;--paper:#fff;--ink:#152843;--dim:#53657b;--tint:#f5f8fc;--blue:#175bea;
            background:var(--paper);color:var(--ink);width:min(1140px,95vw);max-width:96vw;
            height:min(830px,92dvh);max-height:94dvh;position:fixed;inset:0;margin:auto;border-radius:14px;
            border:1px solid var(--edge);text-align:start;white-space:normal;overflow:hidden;
            font-size:14px;line-height:1.5;box-shadow:0 22px 80px #132d5726;overflow-wrap:anywhere
        }
        .dark dialog.sm-masters {--paper:#111c30;--ink:#edf2ff;--dim:#b3c2d9;--edge:#35486b;--tint:#182843;--blue:#79aaff}
        dialog.sm-masters[open] {display:flex;flex-direction:column}
        .sm-masters::backdrop {background:#11284680}
        .sm-masters .md-top {display:flex;gap:10px;align-items:center;justify-content:space-between;padding:14px 20px;border-bottom:1px solid var(--edge)}
        .sm-masters .md-top strong {font-size:19px}
        .sm-masters small {display:block;font-size:13px;color:var(--dim);margin-top:4px}
        .sm-masters .md-body {min-height:0;display:grid;grid-template-columns:minmax(260px,30%) minmax(0,1fr);flex:1}
        .sm-masters .md-catalog,.sm-masters .md-detail {overflow:auto;padding:18px;overscroll-behavior:contain}
        .sm-masters .md-catalog {background:var(--tint);border-right:1px solid var(--edge)}
        .sm-masters form {display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px}
        .sm-masters button,.sm-masters input,.sm-masters select {
            font:inherit;background:var(--paper);color:var(--ink);border:1px solid var(--edge);border-radius:7px;
            max-width:100%;min-width:0;min-height:36px;padding:7px 10px
        }
        .sm-masters input:not([type=checkbox]) {width:100%}
        .sm-masters button:not(:disabled):hover,.sm-masters button[aria-current=true] {border-color:var(--blue)}
        .sm-masters button:disabled {opacity:.55;cursor:not-allowed}
        .sm-masters button.md-primary {background:#165dff;color:#fff;border-color:#165dff}
        .sm-masters button.md-danger {color:#b42318;background:#fff4f1;border-color:#ffb6a7}
        .sm-masters [data-master-id] {width:100%;text-align:start;margin-bottom:8px;padding:13px}
        .sm-masters [data-master-next] {width:100%}
        .sm-masters h2 {font-size:21px;font-weight:650;margin:12px 0 5px}
        .sm-masters h3 {font-size:15px;font-weight:600;margin:18px 0 6px}
        .sm-masters .md-row {display:grid;grid-template-columns:22% 39% 39%;border-bottom:1px solid var(--edge)}
        .sm-masters .md-row>* {padding:8px;min-width:0;overflow-wrap:anywhere}
        .sm-masters .md-row.mark {background:var(--tint)}
        .sm-masters .md-row b {font-weight:600;color:var(--dim)}
        .sm-masters .md-row.mark span:last-child {box-shadow:inset 3px 0 var(--blue)}
        .sm-masters .md-form {margin-top:16px;border:1px solid var(--edge);padding:14px;border-radius:9px}
        .sm-masters .md-form h3 {margin-top:0}
        .sm-masters .md-form label {display:inline-flex;gap:7px;align-items:center;margin:0 12px 5px 0}
        .sm-masters .md-form input[type=checkbox] {padding:0;margin:0;min-height:16px;height:16px;width:16px;accent-color:#165dff}
        .sm-masters .md-form input:not([type=checkbox]) {margin:8px 0 14px}
        .sm-masters [data-master-notice] {min-height:40px;padding:10px 20px;border-top:1px solid var(--edge);color:var(--blue)}
        @media(max-width:760px){
            .sm-masters .md-body {display:block;overflow:auto}
            .sm-masters .md-catalog,.sm-masters .md-detail {overflow:visible;padding:12px;border:0}
            .sm-masters .md-catalog [data-master-list] {max-height:165px;overflow:auto}
            .sm-masters .md-top {padding:12px}
            .sm-masters .md-row {grid-template-columns:50% 50%;font-size:13px}
            .sm-masters .md-row b:first-child {grid-column:1 / -1;padding-bottom:0}
        }
    </style>
    <script>
        window.addEventListener('load', () => setTimeout(() => {
            const box = document.querySelector('[data-masters]');
            if (!box) return;
            const desk = @json($catalogDesk);
            const scope = @json($scope);
            const root = @json(route('admin.regional.masters.index'));
            const token = @json(csrf_token());
            const t = @json(trans('admin::regional'));
            const language = @json(app()->getLocale()).split('_')[0];
            const find = q => box.querySelector(q);
            const dialog = find('dialog');
            const list = find('[data-master-list]');
            const view = find('[data-master-details]');
            const filter = find('[data-master-filter]');
            const message = find('[data-master-notice]');
            const next = find('[data-master-next]');
            const add = (node,tag,text) => {
                const el = document.createElement(tag);
                if (text !== undefined) el.textContent = text;
                node.append(el);
                return el;
            };
            const title = titles => titles[language] || titles.zh || titles.en || titles.ja;
            const uses = scopes => Object.entries(scopes).map(([region,values]) =>
                t[region]+' · '+values.map(value=>t[value]).join(' / ')).join('   ');
            const reset = () => {
                list.replaceChildren();
                view.replaceChildren();
                next.hidden = true;
                delete dialog.dataset.unsaved;
            };
            let turn = 0, cursor, query, busy = false;
            const update = async (path,body,key) => {
                const headers = {'Accept':'application/json','X-Admin-Market':desk.market,'X-Admin-Scope':scope};
                if (body) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-TOKEN':token,'Idempotency-Key':key});
                const response = await fetch(root+path,{method:body?'POST':'GET',headers,
                    credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(10000),
                    body:body ? JSON.stringify(body) : undefined});
                const result = await response.json().catch(()=>null);
                if (!response.ok || !result || response.headers.get('X-Admin-Scope')!==scope || result.meta?.market!==desk.market) {
                    const err = new Error(result?.error?.code || 'failure');
                    err.block = [401,403,419,503].includes(response.status) || response.ok;
                    throw err;
                }
                return result.data;
            };
            const showError = error => {
                if (error.block || error.message==='CURSOR_STALE') reset();
                message.textContent = t[error.message] || t.failure;
            };
            const allow = () => !busy && (!dialog.dataset.unsaved || confirm(t.discard));
            function compare(item) {
                const prior = item.releases.find(r=>r.action==='publish');
                const unpack = data => {
                    if (!data) return {};
                    const attrs = {...data.technical};
                    const specs = attrs.measurements;
                    delete attrs.measurements;
                    const names = Object.fromEntries(['zh','en','ja'].map(lang=>[t.title+' · '+lang,data.titles[lang]]));
                    return {...names,...attrs,...specs,scope:uses(data.scope),until:data.valid_until};
                };
                const old = unpack(prior?.payload);
                const proposed = unpack(item.candidate);
                const row = (key, a, b, col=false) => {
                    const line = add(view,'div');
                    line.className = 'md-row'+(!col && a!==b ? ' mark' : '');
                    add(line,'b',key);
                    for (const value of [a,b]) {
                        const text = ['channel','license_mode','role'].map(k=>t[k]).includes(key) ? t[value] : value;
                        add(line,col?'b':'span',text ?? '—');
                    }
                };
                const suffix = prior ? ' · v'+prior.version+' · '+t['state_'+item.state] : '';
                row(t.compare,t.published_version+suffix,t.candidate+' · v'+item.candidate.version,true);
                for(const key of new Set([...Object.keys(proposed),...Object.keys(old)])) {
                    row(t[key] || key,old[key],proposed[key]);
                }
                row(t.digest,prior?.digest,item.digest);
            }
            function action(item,publish) {
                const name = publish ? 'publish' : 'withdraw';
                const area = add(view,'div');
                area.className = 'md-form';
                add(area,'h3',t[name]);
                const enabled = publish ? item.draft_status==='pending' && !item.missing_locales.length
                    && Date.parse(item.valid_until)>Date.now() && !item.own_draft : item.state==='published';
                if (!desk[name] || !enabled) {
                    add(area,'small',publish && item.own_draft ? t.not_self : t.read_only);
                    return;
                }
                const choices = [];
                let text;
                if (publish) {
                    add(area,'small',t.select_use);
                    for (const [region,options] of Object.entries(item.proposed_scope)) {
                        const group = add(area,'div');
                        for (const use of options) {
                            const label=add(group,'label');
                            const chk=add(label,'input');
                            chk.type='checkbox';
                            chk.value=region+'/'+use;
                            add(label,'span',t[region]+' · '+t[use]);
                            choices.push({chk,region,use});
                        }
                    }
                    text=add(area,'input');
                    text.maxLength=400;
                    text.autocomplete='off';
                    text.placeholder=t.change_note;
                    text.setAttribute('aria-label',t.change_note);
                } else {
                    add(area,'small',uses(item.approved_scope));
                    text=add(area,'select');
                    text.setAttribute('aria-label',t.reason);
                    add(text,'option',t.reason).value='';
                    for (const code of ['license','safety','correction','compliance']) add(text,'option',t[code]).value=code;
                }
                const button=add(area,'button',t[name]);
                button.type='button';
                button.dataset.masterAction=name;
                button.className=publish?'md-primary':'md-danger';
                button.disabled=true;
                let key, intent;
                const edit=()=>{
                    dialog.dataset.unsaved='true';
                    button.disabled=busy || !text.value.trim() || (publish && !choices.some(x=>x.chk.checked));
                };
                area.addEventListener('input',edit);
                area.addEventListener('change',edit);
                button.onclick=async ()=>{
                    if(busy || button.disabled || !confirm(t['check_'+name]))return;
                    const approved={};
                    for(const {chk,region,use} of choices) if(chk.checked) (approved[region]??=[]).push(use);
                    const body = publish
                        ? { version:item.version, draft_ref:item.draft_ref, digest:item.digest,
                            approved_scope:approved,release_note:text.value.trim() }
                        : { version:item.version, reason:text.value, scope:item.approved_scope };
                    if (JSON.stringify(body)!==intent) {
                        key=crypto.randomUUID();
                        intent=JSON.stringify(body);
                    }
                    const id=++turn;
                    busy=button.disabled=true;
                    message.textContent=t.loading;
                    try {
                        const result=await update('/'+item.master_uuid+'/'+name,body,key);
                        if (id!==turn || !dialog.open) return;
                        delete dialog.dataset.unsaved;
                        busy=false;
                        await browse(false,item.master_uuid,t['state_'+result.status]);
                    } catch(error) {
                        if(id===turn)showError(error);
                    } finally {busy=false;button.disabled=false}
                };
            }
            async function select(uuid,notice='') {
                const id=++turn;
                view.replaceChildren();
                delete dialog.dataset.unsaved;
                message.textContent=t.loading;
                for(const row of list.children) row.setAttribute('aria-current',String(row.dataset.masterId===uuid));
                try {
                    const item=await update('/'+uuid);
                    if(id!==turn || !dialog.open)return;
                    add(view,'h2',title(item.titles));
                    add(view,'small',t[item.kind]+' · '+item.master_uuid+' · '+t['state_'+item.draft_status]);
                    if(item.missing_locales.length)add(view,'strong',t.missing+' · '+item.missing_locales.join(' / '));
                    compare(item);
                    if(item.draft_status==='pending')action(item,true);
                    if(item.state==='published')action(item,false);
                    if (item.releases.length) add(view,'h3',t.history);
                    for(const record of item.releases) {
                        const state=record.action==='publish'?'published':'withdrawn';
                        const block=add(view,'div');
                        block.className='md-form';
                        add(block,'b','v'+record.version+' · '+t['state_'+state]+' · '+record.published_at);
                        add(block,'p',uses(record.scope));
                        add(block,'small',record.action==='withdraw'?t[record.release_note]:record.release_note);
                        add(block,'small',t.applied_to+' · '+Object.entries(record.receipts)
                            .map(([r,status])=>t[r]+' '+t['receipt_'+status]).join(' / '));
                        add(block,'small',record.event_id);
                    }
                    if (matchMedia('(max-width:760px)').matches) view.scrollIntoView({block:'start'});
                    else view.closest('.md-detail').scrollTop=0;
                    message.textContent=notice;
                } catch(error){if(id===turn)showError(error)}
            }
            async function browse(append=false,focus=null,notice='') {
                const id=++turn;
                if(!append) {
                    reset();
                    cursor=null;
                    query=new URLSearchParams();
                    for (const [k,v] of new FormData(filter)) if(v.trim())query.set(k,v.trim());
                }
                if(cursor)query.set('cursor',cursor);
                message.textContent=t.loading;
                next.disabled=true;
                try {
                    const data=await update('?'+query);
                    if(id!==turn || !dialog.open)return;
                    for (const row of data.items) {
                        const button=add(list,'button');
                        button.type='button';
                        button.dataset.masterId=row.master_uuid;
                        add(button,'b',title(row.titles));
                        add(button,'small',t[row.kind]+' · '+t['state_'+row.state]+' · v'+row.current_version);
                        add(button,'small',row.master_uuid);
                        if(row.missing_locales.length)add(button,'small',t.missing+' · '+row.missing_locales.join('/'));
                        button.onclick=()=>{if(allow())select(row.master_uuid)};
                    }
                    cursor=data.next_cursor;
                    next.hidden=!cursor;
                    next.disabled=false;
                    message.textContent=list.childElementCount?t.choose:t.no_matches;
                    if(focus)await select(focus,notice);
                } catch(error){if(id===turn)showError(error)}
            }
            find('[data-open-masters]').onclick=()=>{dialog.showModal();browse()};
            find('[data-dismiss-masters]').onclick=()=>{if(allow())dialog.close()};
            dialog.addEventListener('cancel',e=>{if(!allow())e.preventDefault()});
            dialog.addEventListener('close',()=>{turn++;reset();filter.reset();message.textContent=''});
            filter.onsubmit=e=>{e.preventDefault();if(allow())browse()};
            next.onclick=()=>{if(!busy)browse(true)};
            const verify=async ()=>{
                if(!dialog.open || busy || document.hidden)return;
                const id=turn;
                try {await update('?limit=1')} catch(error){if(id===turn){turn++;reset();showError(error)}}
            };
            document.addEventListener('visibilitychange',verify);
            window.addEventListener('pagehide',()=>{turn++;reset();dialog.close()});
            window.addEventListener('pageshow',verify);
            setInterval(verify,30000);
        },0));
    </script>
@endpush
