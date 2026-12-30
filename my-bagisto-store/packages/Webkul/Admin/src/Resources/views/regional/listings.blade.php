<div data-listing-panel v-pre>
    <button type="button" class="text-blue-600" data-listing-open>@lang('admin::regional.listings')</button>
    <dialog class="sm-partners sm-listings" aria-labelledby="listing-title">
        <div class="pd-heading">
            <div>
                <strong id="listing-title">@lang('admin::regional.listings')</strong>
                <small>@lang('admin::regional.listing_hint')</small>
            </div>
            <select aria-label="@lang('admin::regional.market')" data-listing-market>
                @foreach ($listingDesk as $entry)
                    <option value="{{ $entry['market'] }}">{{ trans('admin::regional.'.$entry['region']) }} · {{ $entry['market'] }}</option>
                @endforeach
            </select>
            <button type="button" data-listing-close>@lang('admin::regional.close')</button>
        </div>
        <div class="pd-columns">
            <div class="pd-directory">
                <div class="ld-tabs">
                    <button type="button" data-listing-browse>@lang('admin::regional.listing_registered')</button>
                    <button type="button" data-listing-new hidden>@lang('admin::regional.listing_new')</button>
                </div>
                <div data-listing-list></div>
                <button type="button" data-listing-more hidden>@lang('admin::regional.partner_more')</button>
            </div>
            <div class="pd-sheet" data-listing-sheet></div>
        </div>
        <div role="status" aria-live="polite" data-partner-notice data-listing-message></div>
    </dialog>
</div>
@include('admin::regional.review-panel-style')
@push('scripts')
    <style>
        .sm-listings .ld-tabs {display:flex;gap:6px;flex-wrap:wrap}
        .sm-listings [data-listing-list] button {display:block;width:100%;text-align:start;margin-top:9px}
        .sm-listings [data-listing-list] b {display:block}
        .sm-listings .ld-multi {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(178px,100%),1fr));gap:10px;margin:12px 0}
        .sm-listings .ld-multi .pd-card {margin:0;background:var(--soft)}
        .sm-listings .ld-buttons {display:flex;align-items:center;gap:10px;flex-wrap:wrap}
        .sm-listings [data-stock] summary {color:#194893;cursor:pointer;font-weight:600}
        .dark .sm-listings [data-stock] summary {color:#b3d5ff}
        .sm-listings [data-stock] details[open] {display:grid;gap:8px}
        .sm-listings [data-stock] input {width:100%;min-width:0}
        .sm-listings .ld-buttons .ld-stop {color:#a2300f;background:#fff2ed}
        .sm-listings .pd-sheet .ld-label {color:var(--muted);font-size:12px;font-weight:600}
    </style>
    <script>
        window.addEventListener('load', () => setTimeout(() => {
            const panel=document.querySelector('[data-listing-panel]');
            if (!panel) return;
            const desks=@json($listingDesk);
            const t=@json(trans('admin::regional'));
            const scope=@json($scope), token=@json(csrf_token());
            const routes={listings:@json(route('admin.regional.listings.index')),offers:@json(route('admin.regional.offers.index')),
                resources:@json(route('admin.regional.resources.index'))};
            const language=@json(app()->getLocale()).split('_')[0];
            const dialog=panel.querySelector('dialog');
            const get=k=>panel.querySelector('[data-listing-'+k+']');
            const market=get('market'),list=get('list'),view=get('sheet'),message=get('message');
            let desk=desks[0],busy=false,generation=0,creating=false,cursor=null;
            const add=(node,tag,text,cls)=>{
                const el=document.createElement(tag);
                if(text!==undefined)el.textContent=text;
                if(cls)el.className=cls;
                node.append(el);
                return el;
            };
            const tell=(msg='',error=false)=>{message.textContent=msg;message.toggleAttribute('data-error',error)};
            const clean=()=>{
                list.replaceChildren();view.replaceChildren();
                get('more').hidden=true;get('new').hidden=true;
                delete dialog.dataset.unsaved;
            };
            const allow=()=>!busy&&(!dialog.dataset.unsaved||confirm(t.discard));
            async function api(route,params={},body=null,key=null,path='') {
                const headers={'X-Admin-Scope':scope,'X-Admin-Market':desk.market,Accept:'application/json'};
                if(body)Object.assign(headers,{'X-CSRF-TOKEN':token,'Content-Type':'application/json','Idempotency-Key':key});
                const res=await fetch(routes[route]+path+(body?'':'?'+new URLSearchParams(params)),{
                    method:body?'POST':'GET',cache:'no-store',redirect:'error',headers,body:body?JSON.stringify(body):undefined});
                const parsed=await res.json().catch(()=>null);
                if(!res.ok||!parsed?.data||parsed.meta?.market!==desk.market||res.headers.get('X-Admin-Scope')!==scope)
                    throw new Error(parsed?.error?.code||'REGION_UNAVAILABLE');
                return parsed.data;
            }
            async function run(action) {
                if(busy)return;
                const id=++generation;
                busy=market.disabled=true;
                tell(t.loading);
                try {await action(id)} catch(error) {
                    if(id!==generation)return;
                    if(['ACTION_DENIED','NOT_FOUND','FEATURE_DISABLED','REGION_UNAVAILABLE'].includes(error.message))clean();
                    tell(t[error.message]||t.failure,true);
                } finally {if(id===generation)busy=market.disabled=false}
            }
            function submit(node,op,collect,path='') {
                const labels={create:'listing_new',publish:'listing_release',withdraw:'listing_stop',attach:'listing_attach',price:'rate_confirm'};
                const b=add(node,'button',t[labels[op]],op==='withdraw'?'ld-stop':'pd-primary');
                b.type='button';
                b.dataset.submit=op;
                let previous,key;
                b.onclick=()=>{
                    if(busy)return;
                    const body=collect();
                    if(!body||!confirm(t.listing_confirm))return;
                    const content=JSON.stringify(body);
                    if(previous!==content){previous=content;key=crypto.randomUUID()}
                    run(async id=>{
                        const ack=await api(op==='attach'||op==='price'?'offers':'listings',{},body,key,path);
                        if(id!==generation)return;
                        delete dialog.dataset.unsaved;
                        await browse(id,false,false);
                        if(id!==generation)return;
                        await details(id,ack.listing_ref||ack.ref);
                        if(id===generation)tell(t.saved);
                    });
                };
            }
            function choice(item) {
                const form=add(view,'form');
                form.onsubmit=e=>e.preventDefault();
                const field=add(form,'label',t.flow);
                const pick=add(field,'select');
                for(const flow of ['rent','buy','skills','develop','parts','support'])add(pick,'option',t[flow]).value=flow;
                pick.onchange=()=>{dialog.dataset.unsaved='true'};
                submit(form,'create',()=>({
                    product_ref:item.product_ref,source:item.source,link_ref:item.link_ref,channel:item.channel,flow:pick.value,
                    translation_refs:Object.values(item.translations).map(x=>x.ref)
                }));
            }
            function amount(value) {
                if(!value)return t.rate_unknown;
                const digits=value.amount_minor.padStart(value.exponent+1,'0');
                const n=value.exponent?digits.slice(0,-value.exponent)+'.'+digits.slice(-value.exponent):digits;
                return value.currency+' '+n;
            }
            function showRate(card,value,pending=false) {
                const line=add(card,'div',undefined,'pd-card');
                line.dataset.rate=value.kind;
                const label=pending&&value.kind==='transaction'?t.rate_pending:
                    (pending?t.rate_pending:t.rate_live)+' · '+t['rate_'+value.kind];
                add(line,'b',label);
                if(value.money)add(line,'div',amount(value.money)+' · '+t['rate_'+value.unit]);
                const scope=value.scope;
                if(scope) {
                    const tax=[t['rate_'+value.tax_mode]];
                    if(Number.isInteger(scope.tax_bps))tax.push((scope.tax_bps/100)+'%');
                    if(scope.rounding)tax.push(t['rate_'+scope.rounding]);
                    add(line,'small',tax.join(' · '));
                    add(line,'div',t.rate_deposit+' '+amount(value.deposit));
                    add(line,'small',t.rate_freight+' '+amount(scope.freight)+' · '+t.rate_install+' '+amount(scope.installation));
                }
                if(value.price_version!==null)add(line,'small',t.rate_version+' '+value.price_version);
                if(value.valid_until&&!pending)add(line,'small',t.until+' '+value.valid_until);
                return line;
            }
            function reviewPrice(card,row) {
                if(row.price)showRate(card,row.price);
                const d=row.pending_price;
                if(!d||!desk.price)return;
                const line=showRate(card,d.price,true);
                add(line,'div',d.tier+' · '+d.valid_from+' – '+d.valid_to);
                add(line,'small',t.rate_terms+' '+d.terms_ref);
                add(line,'small',t.rate_review+' '+d.approval_ref);
                submit(line,'price',()=>d,'/'+row.ref+'/prices');
            }
            function stockCard(card,row,item) {
                const stock=row.stock;
                if(!desk.resources||!stock)return;
                const box=add(card,'div',undefined,'pd-card');
                box.dataset.stock=stock.status||'member';
                const member=Boolean(stock.kind);
                if(member) {
                    add(box,'b',t['calendar_'+stock.kind]+' · '+stock.ref.slice(0,8));
                    add(box,'small',t.stock_review+' '+stock.review_count);
                    if(stock.paused)add(box,'div',t.calendar_paused);
                } else add(box,'b',t.stock_title+' · '+t['stock_'+stock.status]);
                if(Number.isInteger(stock.available)) {
                    add(box,'div',t.stock_available+' '+stock.available+' · '+t.stock_held+' '+stock.reserved);
                    add(box,'small',t.stock_ledger);
                }
                if(stock.status==='unverified')add(box,'small',t['stock_'+stock.reason]);
                if(stock.paused&&stock.until)add(box,'small',t.until+' '+stock.until);
                if(!desk.pause||stock.paused)return;
                const group=add(box,'details');
                add(group,'summary',member?t.calendar_stop:t.stock_stop);
                add(group,'small',member?t.calendar_note:t.stock_stop_note);
                const reason=add(add(group,'label',t.reason),'input');
                reason.required=true;
                reason.maxLength=200;
                reason.dataset.stockReason='';
                const until=add(add(group,'label',t.stock_utc),'input');
                until.type='datetime-local';
                until.dataset.stockUntil='';
                reason.oninput=until.oninput=()=>{dialog.dataset.unsaved='true'};
                const buttons=add(group,'div',undefined,'ld-buttons');
                const button=add(buttons,'button',member?t.calendar_stop:t.stock_stop,'ld-stop');
                button.type='button';
                button.dataset.submit='pause';
                let intent,key;
                button.onclick=()=>{
                    if(busy||!reason.reportValidity()||!until.reportValidity())return;
                    if(!reason.value.trim())return tell(t.VALIDATION_FAILED,true);
                    const body={version:stock.version,reason:reason.value.trim(),until:until.value?until.value+':00Z':null};
                    if(!confirm(member?t.calendar_confirm:t.stock_confirm))return;
                    const next=JSON.stringify(body);
                    if(next!==intent){intent=next;key=crypto.randomUUID()}
                    run(async id=>{
                        const ack=await api('resources',{},body,key,'/'+stock.ref+'/pause');
                        if(id!==generation)return;
                        delete dialog.dataset.unsaved;
                        await details(id,item.ref);
                        if(id===generation)tell((member?t.calendar_paused:t.stock_paused)+' · '+t.stock_review+' '+(ack.review_count??t.stock_unknown));
                    });
                };
            }
            async function supply(id,item,candidate,target,token=null) {
                const q={listing_ref:item.ref,limit:10};
                if(candidate)q.candidates='1';
                if(token)q.cursor=token;
                const data=await api('offers',q);
                if(generation!==id)return;
                if(!token)add(target,'h3',candidate?t.listing_sources:t.listing_offers);
                if(!data.items.length&&!token)add(target,'small',t.empty);
                for(const row of data.items) {
                    const card=add(target,'div',undefined,'pd-card');
                    if(row.blocked){add(card,'small',row.ref);add(card,'span',t[row.blocked]||t.inactive,'pd-badge pd-warn');continue}
                    add(card,'b',row.partner+' · '+row.city+' · '+t['partner_'+row.mode]);
                    add(card,'small',row.sku+' · '+t['listing_source_'+row.stock_kind]+' · '+row.source_code);
                    add(card,'small',t.listing_limit+'  '+t['listing_ceiling_'+row.ceiling]+
                        (row.blocked_at?' · '+t.listing_next+'  '+t[row.blocked_at]:''));
                    add(card,'small',t.until+'  '+row.valid_to);
                    if(!candidate) {
                        add(card,'small',t.listing_offer+'  '+row.ref);
                        add(card,'span',t['listing_'+row.status],'pd-badge');
                        reviewPrice(card,row);
                        stockCard(card,row,item);
                        for(const stock of row.members||[])stockCard(card,{stock},item);
                    } else submit(card,'attach',()=>({listing_ref:item.ref,sku_ref:row.sku_ref,source_ref:row.source_ref,
                        capability_ref:row.capability_ref,stock_kind:row.stock_kind,mode:row.mode}));
                }
                if(data.next_cursor) {
                    const button=add(target,'button',t.partner_more);
                    button.onclick=()=>run(async seq=>{await supply(seq,item,candidate,target,data.next_cursor);button.remove();tell()});
                }
            }
            async function details(id,ref) {
                const q={q:ref};
                if(creating)q.candidates='1';
                const data=await api('listings',q);
                if(id!==generation)return;
                const item=data.items[0];
                if(!item)throw new Error('NOT_FOUND');
                view.replaceChildren();view.scrollTop=0;
                delete dialog.dataset.unsaved;
                for(const node of list.children)node.setAttribute('aria-current',String(node.dataset.ref===item.ref));
                add(view,'strong',item.sku||item.ref);
                if(!creating) add(view,'span',t['listing_'+item.status]+' · '+t.listing_revision+' '+item.release_rev,'pd-badge');
                if(item.blocked)add(view,'div',t[item.blocked]||t.inactive,'pd-badge pd-warn');
                else {
                    add(view,'small',[item.channel,item.source==='local_only'?t.listing_local:t.listing_shared,t[item.flow]].filter(Boolean).join(' · '));
                    const grid=add(view,'div',undefined,'ld-multi');
                    for(const lang of ['zh','en','ja']) {
                        const cell=add(grid,'div',undefined,'pd-card');
                        const text=item.translations[lang];
                        add(cell,'div',lang.toUpperCase(),'ld-label');
                        add(cell,'b',text.title);
                        add(cell,'div',text.description);
                        add(cell,'small','SEO · '+text.seo_title);
                    }
                }
                if(creating) {
                    if(!item.blocked&&desk.create)choice(item);
                } else {
                    const eligible=desk.publish&&item.can_review&&!item.blocked;
                    if(item.status!=='withdrawn'&&(eligible||desk.withdraw)) {
                        const form=add(view,'form');
                        form.onsubmit=e=>e.preventDefault();
                        const comment=add(add(form,'label',t.reason),'input');
                        comment.maxLength=200;comment.required=true;comment.autocomplete='off';
                        comment.oninput=()=>{dialog.dataset.unsaved='true'};
                        const buttons=add(form,'div',undefined,'ld-buttons');
                        for(const op of ['publish','withdraw']) {
                            if(!desk[op]||(op==='publish'&&!eligible))continue;
                            submit(buttons,op,()=>comment.reportValidity()?{version:item.version,reason:comment.value.trim(),
                                effective_at:data.server_time}:null,'/'+item.ref+'/'+op);
                        }
                    }
                    if(desk.offers&&!item.blocked){
                        add(view,'small',t.listing_terms);
                        await supply(id,item,false,add(view,'div'));
                        if(id===generation&&item.status==='draft'&&desk.attach)await supply(id,item,true,add(view,'div'));
                    }
                }
                if(id===generation)tell();
            }
            async function browse(id,source,more=false) {
                const q={limit:20};
                creating=source;
                if(source)q.candidates='1';
                if(more)q.cursor=cursor;
                else clean();
                const data=await api('listings',q);
                if(generation!==id)return;
                get('new').hidden=!desk.create;
                get('new').setAttribute('aria-current',String(source));
                get('browse').setAttribute('aria-current',String(!source));
                for(const row of data.items){
                    const b=add(list,'button');
                    b.dataset.ref=row.ref;
                    add(b,'b',row.translations?.[language]?.title||row.sku||row.ref);
                    add(b,'small',row.blocked?(t[row.blocked]||t.inactive):
                        [row.sku,source?row.channel:t[row.flow],source?'':t['listing_'+row.status]].filter(Boolean).join(' · '));
                    b.onclick=()=>{if(allow())run(n=>details(n,row.ref))};
                }
                cursor=data.next_cursor;
                get('more').hidden=!cursor;
                if(!more)add(view,'small',list.childElementCount?t.listing_choose:t.empty);
                tell(desk.create||desk.publish?'':t.read_only);
            }
            get('open').onclick=()=>{dialog.showModal();run(id=>browse(id,false))};
            get('browse').onclick=()=>{if(allow())run(id=>browse(id,false))};
            get('new').onclick=()=>{if(allow())run(id=>browse(id,true))};
            get('more').onclick=()=>run(id=>browse(id,creating,true));
            get('close').onclick=()=>{if(allow())dialog.close()};
            market.onchange=()=>{
                if(!allow()){market.value=desk.market;return}
                desk=desks[market.selectedIndex];
                run(id=>browse(id,false));
            };
            dialog.addEventListener('cancel',e=>{if(!allow())e.preventDefault()});
            dialog.addEventListener('close',()=>{generation++;busy=market.disabled=false;clean();tell()});
            const refresh=async ()=>{
                if(!dialog.open||document.hidden||busy)return;
                const id=generation;
                try {await api('listings',{limit:1})}
                catch(e){if(id===generation){generation++;clean();tell(t[e.message]||t.failure,true)}}
            };
            document.addEventListener('visibilitychange',refresh);
            window.addEventListener('pagehide',()=>{generation++;clean();dialog.close()});
            setInterval(refresh,30000);
        },0));
    </script>
@endpush
