(function($) {
'use strict';
if (!window.afcVendoSales) return;
const STORAGE_KEY = 'afcn_vendo_quick_queue_v1';
const MAX_QUEUE = 300;
let showSettings=()=>{}, updateCard=()=>{}, batchRunning=false;
let enabled = false, busy = false, sheetBusy = false, resetBusy = false, autoReset = false, sheetConnected = false, queue = [], search, panel, root, resultList, amountInput, hint, collectorInput, summary, connectInfo;
const cashFmt = new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
function el(tag, klass, content) {
    const node = document.createElement(tag);
    if (klass) node.className = klass;
    if (content !== undefined) node.textContent = content;
    return node;
}
function store() {
    try { window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(queue.slice(-MAX_QUEUE))); } catch(e) {}
}
function restore() {
    try {
        const data = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) || '[]');
        if (!Array.isArray(data)) return;
        queue = data.slice(-MAX_QUEUE).filter(x => x && /^[a-zA-Z0-9-]{16,64}$/.test(x.id) && Number.isInteger(x.number) && x.number >= 0 && x.number <= 499 && /^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/.test(x.amount) && typeof x.collector === 'string');
        queue.forEach(x => { if (x.state === 'sending') x.state = 'check'; if (x.state === 'sheet_syncing') x.state = 'sheet_pending'; if (x.state === 'saved' && x.wpId) x.state = 'sheet_pending'; if (x.state === 'resetting') x.state = 'reset_review'; });
        store();
    } catch(e) { queue = []; }
}
function uuid() {
    if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
    return 'quick-' + Date.now() + '-' + Math.random().toString(36).slice(2);
}
function renderQueue() {
    if (!resultList) return;
    resultList.replaceChildren();
    const pending = queue.filter(x => ['pending','sending','sheet_pending','sheet_syncing','reset_pending','resetting'].includes(x.state)).length;
    const synced = queue.filter(x => x.state === 'synced' || x.state === 'reset_complete').length;
    const errors = queue.filter(x => ['error','check','sheet_error','reset_review'].includes(x.state)).length;
    summary.textContent = 'Queue · '+synced+' saved'+(pending?' · '+pending+' pending':'')+(errors?' · '+errors+' need attention':'');
    updateCard();
    queue.slice().reverse().forEach(x => {
        const row = el('div','afcn-quick-log-item');
        const state = x.state === 'reset_complete' ? 'WP + Sheet saved · ESP reset verified' :
            x.state === 'reset_pending' ? 'WP + Sheet saved · ESP reset queued' :
            x.state === 'resetting' ? 'WP + Sheet saved · Resetting ESP…' :
            x.state === 'reset_review' ? 'WP + Sheet saved · ESP needs review: ' + (x.message || 'Do not repeat reset') :
            x.state === 'synced' ? 'WP + Google Sheet saved (no reset)' :
            x.state === 'sheet_pending' ? 'WP saved · Sheet queued' :
            x.state === 'sheet_syncing' ? 'WP saved · Syncing Sheet…' :
            x.state === 'saved' ? 'WP saved · Sheet not connected' :
            x.state === 'sending' ? 'Saving to WP…' : x.state === 'pending' ? 'Queued' :
            x.state === 'check' ? 'Check uncertain WP result' :
            x.state === 'sheet_error' ? 'WP saved · Sheet failed: ' + (x.message || 'Retry') :
            'WP save failed: ' + (x.message || 'Try again');
        row.append(el('span','', '#' + x.number + ' · ' + x.owner + ' · ' + cashFmt.format(Number(x.amount))),
                   el('small', 'afcn-quick-status is-' + x.state, state));
        if (['error','check','sheet_error'].includes(x.state)) {
            const retry = el('button','afcn-quick-retry','Retry');
            retry.type='button';
            retry.addEventListener('click',function() {
                x.state = x.wpId ? 'sheet_pending' : 'pending';
                x.message = ''; store(); renderQueue(); drain(); drainSheet();
            });
            row.appendChild(retry);
        }
        resultList.appendChild(row);
    });
}
function sheetApi(operation, fields) {
    return $.post(afcVendoSales.ajaxUrl,Object.assign({
        action:'afcn_vendo_sheet',nonce:afcVendoSales.nonce,operation:operation
    },fields||{}));
}
function drainSheet() {
    if(sheetBusy || !sheetConnected) return;
    const next=queue.find(x => x.state === 'sheet_pending' && x.wpId);
    if(!next) return;
    sheetBusy=true; next.state='sheet_syncing';store();renderQueue();
    sheetApi('sync',{collection_id:next.wpId,entry_tab:next.entryTab||'',entry_owner:next.owner}).done(function(reply) {
        if(reply && reply.success && reply.data && reply.data.verified) {
            next.state=next.reset_requested ? 'reset_pending' : 'synced';next.tab=reply.data.tab;next.sheetRow=reply.data.row;
        } else {
            next.state='sheet_error';next.message=reply && reply.data && reply.data.message || 'Google Sheet did not confirm the value';
        }
    }).fail(function(xhr) {
        next.state='sheet_error';
        next.message=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Google connection failed';
    }).always(function(){sheetBusy=false;store();renderQueue();drainSheet();drainReset();});
}
function drainReset() {
    if(resetBusy) return;
    const next=queue.find(x => x.state === 'reset_pending' && x.wpId);
    if(!next) return;
    resetBusy=true;next.state='resetting';store();renderQueue();
    $.post(afcVendoSales.ajaxUrl,{
        action:'afcn_vendo_collection_reset', nonce:afcVendoSales.nonce,
        collection_id:next.wpId
    }).done(function(reply) {
        if(reply && reply.success && reply.data && reply.data.status === 'complete'){
            next.state='reset_complete';
        }else{
            next.state='reset_review';
            next.message=reply && reply.data && reply.data.message || 'Reset not confirmed; inspect ESP8266';
        }
    }).fail(function(xhr){
        next.state='reset_review';
        next.message=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ||
            'Connection lost during reset; do not attempt again without inspecting ESP8266';
    }).always(function(){
        resetBusy=false;store();renderQueue();drainReset();
    });
}
function drain() {
    if (busy) return;
    const next = queue.find(x => x.state === 'pending');
    if (!next) { renderQueue(); return; }
    busy = true; next.state = 'sending'; store(); renderQueue();
    $.post(afcVendoSales.ajaxUrl, {
        action:'afcn_vendo_collection', nonce:afcVendoSales.nonce, operation:'save',
        number:next.number, collector:next.collector, actual:next.amount,
        notes:'Quick Entry; Google Sheets not yet synced; no counter reset.',
        request_id:next.id
    }).done(function(resp) {
        if (resp && resp.success && resp.data && resp.data.saved) {
            next.state='sheet_pending';
            next.wpId = Number(resp.data.id) || 0;
        } else {
            next.state='error';
            next.message = resp && resp.data && resp.data.message || 'Server did not confirm saving';
        }
    }).fail(function() {
        // Server may have committed before connection dropped. Retry uses same idempotency ID.
        next.state='check';
        next.message='Connection lost; verify then retry';
    }).always(function() {
        busy = false; store(); renderQueue(); drain(); drainSheet();drainReset();
    });
}
function setHint(message, isError) {
    if (!hint) return;
    hint.textContent = message;
    hint.classList.toggle('is-error',!!isError);
}
function resetToSearch() {
    if (amountInput) {
        amountInput.value = '';
        amountInput.disabled = true;
    }
    if (search) {
        search.value = '';
        search.dispatchEvent(new Event('input',{bubbles:true}));
        if(panel?.classList.contains("afcn-finding"))search.focus({preventScroll:true});
    }
}
let chosenNumber = null, chosenOwner = '';
let order=[], orderTab='', selectedTab='', cursor=0;
function advance(){
    chosenNumber=null; chosenOwner=''; selectedTab='';
    while(cursor<order.length){
        const next=order[cursor++];
        if(queue.some(item=>item.number===next.number))continue;
        search.value='';
        search.dispatchEvent(new Event('input',{bubbles:true}));
        choose(next.number,next.owner,orderTab);
        return;
    }
    updateCard();
    resetToSearch();
    setHint(orderTab?'End of matched blank rows. Search manually or refresh the preview.':'Search for the next owner.',false);
}
function choose(number,owner,tab='') {
    const index=order.findIndex(x=>x.number===number);
    if(index>=0)cursor=index+1;
    selectedTab=tab;
    chosenNumber=number; chosenOwner=owner;
    amountInput.disabled = false; amountInput.value = '';
    setHint('',false);
    if(panel)panel.classList.remove('afcn-finding');
    updateCard();
    amountInput.focus({preventScroll:true});
}
function searchEnter(ev) {
    if (!enabled || ev.target !== search || ev.key !== 'Enter' || ev.isComposing) return;
    ev.preventDefault(); ev.stopImmediatePropagation();
    const query=search.value.trim();
    if (!query) { setHint('Search a Vendo number or owner first.',true); return; }
    const buttons=Array.from(panel.querySelectorAll('[data-vendo-results] [data-vendo-number]'));
    const exact=buttons.filter(b => String(b.dataset.vendoNumber) === query);
    const candidates = exact.length ? exact : buttons;
    if (candidates.length !== 1) {
        setHint(!candidates.length ? 'No Vendo matches your search.' :
            candidates.length + ' matches: refine your search or click the correct row.',true);
        return;
    }
    const b=candidates[0];
    const name=(b.querySelector('strong') && b.querySelector('strong').textContent || '').replace(/^#\d+\s*·\s*/,'');
    choose(Number(b.dataset.vendoNumber),name);
}
function amountEnter(ev) {
    if (ev.key !== 'Enter' || ev.isComposing) return;
    ev.preventDefault();
    if (amountInput.disabled || chosenNumber === null) return;
    if(ev.repeat)return;
    submitAmount(ev.ctrlKey);
}
function submitAmount(skip){
    if(skip){advance();return;}
    const value=amountInput.value.trim();
    const collector=collectorInput.value.trim();
    if (!collector || collector.length > 120) {
        setHint('Enter the employee/collector name in the Quick Entry toolbar.',true);
        showSettings();collectorInput.focus(); return;
    }
    if (!/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/.test(value)) {
        setHint('Enter a valid peso amount (up to 2 decimals).',true);
        amountInput.focus(); return;
    }
    if (queue.length >= MAX_QUEUE && queue.some(x => x.state !== 'synced')) {
        setHint('Queue is full. Resolve or finish queued items first.',true); return;
    }
    if (queue.some(x => x.number === chosenNumber && x.state !== 'error' && x.state !== 'check')) {
        setHint('This Vendo was already submitted in this session. Check the log to avoid a duplicate.',true); return;
    }
    const item={id:uuid(),number:chosenNumber,owner:chosenOwner,amount:value,collector:collector,
        state:'pending',entryTab:selectedTab,reset_requested:autoReset,addedAt:Date.now()};
    queue.push(item); store(); renderQueue();
    advance();
    drain();
}
function directoryEditor(title, onChange) {
    const panel=el('details','afcn-directory');
    const heading=el('summary','','VENDO Directory');
    const tools=el('div','afcn-directory-tools');
    const filter=el('input');
    filter.type='search';filter.placeholder='Find owner, alias, location or number';
    filter.setAttribute('aria-label','Search VENDO Directory');
    const button=text=>{const b=el('button','',text);b.type='button';return b;};
    const refresh=button('Sync now'),add=button('Add Vendo'),save=button('Save to sheet'),cancel=button('Cancel');
    const status=el('p');
    status.setAttribute('aria-live','polite');
    const list=el('div','afcn-directory-list'),editor=el('div','afcn-directory-editor');
    const fields={};
    for(const [key,label] of Object.entries({owner:'Owner',raw:'Vendo #',location:'Location',aliases:'Aliases (separate with |)',notes:'Notes'})){
        const wrap=el('label','',label);
        fields[key]=el('input');fields[key].maxLength=500;
        if(key==='raw')fields[key].inputMode='numeric';
        wrap.append(fields[key]);editor.append(wrap);
    }
    editor.append(save,cancel);editor.hidden=true;
    tools.append(filter,refresh,add);panel.append(heading,tools,status,editor,list);
    title.after(panel);
    let data,line=0,pending=false;
    function edit(id){
        if(pending)return;
        line=id;
        const row=data.rows[id]||{};
        for(const [k,input] of Object.entries(fields))input.value=row[k]??'';
        editor.hidden=false;list.hidden=true;tools.hidden=true;
        fields.owner.focus();
    }
    function close(){
        editor.hidden=true;list.hidden=false;tools.hidden=false;
    }
    function render(){
        list.replaceChildren();
        if(!data)return;
        const term=filter.value.trim().toLowerCase();
        for(const [id,r] of Object.entries(data.rows)){
            const label=[r.owner,r.location,r.aliases,r.issue].filter(Boolean).join(' · ');
            if(!(label+' '+r.raw).toLowerCase().includes(term))continue;
            const b=button('');
            b.append(el('strong','',r.raw===''?'—':'#'+r.raw),el('span','',label),el('small','','Edit'));
            if(r.issue)b.className='needs-review';
            b.onclick=()=>edit(id);list.append(b);
        }
        if(!list.childElementCount)list.textContent='No matching records.';
    }
    async function sync(write=false){
        if(pending)return;
        pending=save.disabled=refresh.disabled=add.disabled=cancel.disabled=true;
        const payload={action:'afcn_vendo_directory',nonce:afcVendoSales.nonce,operation:write?'save':'read'};
        if(write){
            payload.line=line;payload.version=data.version;
            for(const [k,input] of Object.entries(fields))payload[k]=input.value.trim();
        }
        status.textContent=write?'Saving and verifying…':'Reading VENDO Directory…';
        try{
            const reply=await $.post(afcVendoSales.ajaxUrl,payload);
            if(!reply.success)throw Error(reply.data?.message || 'Directory unavailable');
            const previous=data?.version;
            data=reply.data;
            const rows=Object.values(data.rows);
            status.textContent=(write?'Saved and verified. ':'Synced. ')+rows.length+' records · '+rows.filter(r=>r.issue).length+' need review';
            afcVendoSales.owners.splice(0,afcVendoSales.owners.length,...data.search);
            close();render();
            if(write || previous!==data.version)onChange();
        }catch(e){
            status.textContent=e.responseJSON?.data?.message || e.message || 'Sync failed. Check the sheet before retrying.';
        }finally{
            pending=save.disabled=refresh.disabled=cancel.disabled=false;add.disabled=!data;
        }
    }
    filter.oninput=render;refresh.onclick=()=>sync();add.onclick=()=>edit(0);
    cancel.onclick=close;save.onclick=()=>sync(true);
    panel.ontoggle=()=>{if(panel.open && editor.hidden)sync();};
    // Refresh the search list when VENDO opens, without interrupting an edit.
    const host=title.parentElement;
    new MutationObserver(()=>{
        if(!host.hidden && editor.hidden)sync();
    }).observe(host,{attributes:true,attributeFilter:['hidden']});
    if(!host.hidden)sync();
}
function setup() {
    panel=document.getElementById('afc-vendo-panel');
    search=document.getElementById('afc-vendo-search');
    if (!panel || !search || document.getElementById('afcn-quick-mode')) return !!document.getElementById('afcn-quick-mode');
    const title=panel.querySelector('.afc-vendo-heading');
    if (!title) return false;
    const toggle=el('button','afcn-quick-toggle','Quick Entry');
    toggle.id='afcn-quick-mode'; toggle.type='button'; toggle.setAttribute('aria-pressed','false');
    title.append(toggle);
    root=el('div','afcn-quick-root'); root.hidden=true;

    const collectorLabel=el('label','', 'Collected by');
    collectorInput=el('input','afcn-quick-collector');
    collectorInput.type='text'; collectorInput.maxLength=120;
    collectorInput.value=afcVendoSales.currentUser || '';
    collectorLabel.appendChild(collectorInput);
    const inputLabel=el('label','afcn-cash');
    amountInput=el('input','afcn-quick-amount');
    amountInput.type='number'; amountInput.min='0'; amountInput.max='999999999'; amountInput.step='0.01';
    amountInput.disabled=true;

    const skip=el('button','','Skip');
    skip.type='button';skip.onclick=advance;

    hint=el('p','afcn-quick-hint','Loading next owner…');
    hint.setAttribute('aria-live','polite');


    summary=el('span','','0 pending · 0 WP saved');

    resultList=el('div','afcn-quick-log');
    const connect=el('div','afcn-quick-sheet-connect');
    const sheetInput=el('input','afcn-quick-sheet-url');
    sheetInput.type='url'; sheetInput.placeholder='Vendo 2026 sheet URL';
    const connectBtn=el('button','','Connect Sheet'); connectBtn.type='button';
    connectInfo=el('small','','Checking Google Sheet connection…');
    sheetInput.setAttribute('aria-label','Connected Google Sheet URL');
    connect.append(sheetInput,connectBtn,connectInfo);
    connectBtn.disabled=true;
    connectBtn.addEventListener('click',function() {
        connectBtn.disabled=true;connectInfo.textContent='Connecting…';
        sheetApi('connect',{url:sheetInput.value.trim()}).done(function(reply){
            if(reply && reply.success && reply.data && reply.data.connected){
                sheetConnected=true; connectInfo.textContent='Google Sheet connected';
                sheetInput.value=reply.data.url;updateCard();
                queue.filter(x=>x.state==='saved').forEach(x=>x.state='sheet_pending');
                store();renderQueue();drainSheet();
            } else connectInfo.textContent=reply && reply.data && reply.data.message || 'Could not connect';
        }).fail(function(xhr){
            connectInfo.textContent=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Google connection failed';
        }).always(function(){connectBtn.disabled=false;});
    });
    sheetApi('status').done(function(reply){
        sheetConnected=!!(reply && reply.success && reply.data && reply.data.connected);
        if(sheetConnected && !sheetInput.value)sheetInput.value=reply.data.url || '';
        connectInfo.textContent=sheetConnected?'Connected to Vendo 2026':'Connect your Vendo 2026 sheet to enable sync';
        updateCard();if(sheetConnected)drainSheet();
    }).fail(function(){connectInfo.textContent='Could not check Sheet connection';}).always(()=>{connectBtn.disabled=false;});
    const optin=el('label','afcn-quick-reset-toggle');
    const resetCheck=el('input');
    resetCheck.type='checkbox';resetCheck.checked=false;
    const resetWords=el('span','',
       'Reset Current + Total after each verified entry');
    resetWords.prepend(el('strong','','Auto-reset ESP'));
    optin.append(resetCheck,resetWords);
    resetCheck.addEventListener('change',function(){
        if(this.checked && !window.confirm('Enable irreversible ESP8266 Current and Total Sales resets for NEW Quick Entry collections? Only after the exact Google Original amount has been verified. Each reset will be skipped if the live ESP counts changed. Test one Vendo first.')){
            this.checked=false;
        }
        autoReset=!!this.checked;
    });
    // One-click recovery for collections already typed manually in Google Sheets.
    const importer=el('div','afcn-quick-import');
    const importTab=el('input','afcn-quick-import-tab');
    importTab.type='text';importTab.placeholder='Collection tab, e.g. 12/15/26';
    importTab.setAttribute('aria-label','Collection date tab');
    const previewBtn=el('button','','Preview Sheet → WP');
    previewBtn.type='button';
    const importMsg=el('span','afcn-quick-import-status','Imports existing Original values into WP. No ESP resets.');
    importer.append(importTab,previewBtn,importMsg);
    previewBtn.addEventListener('click',function(){
        if(!sheetConnected){
            importMsg.textContent='Connect the Vendo 2026 Google Sheet first.';return;
        }
        previewBtn.disabled=true;importMsg.textContent='Checking entered amounts…';
        const tab=importTab.value.trim();
        const importApi=(operation)=>$.post(afcVendoSales.ajaxUrl,{
            action:'afcn_vendo_sheet_import',nonce:afcVendoSales.nonce,
            operation:operation,tab:tab
        });
        importApi('preview').done(function(resp){
            if(!resp || !resp.success){
                importMsg.textContent=resp && resp.data && resp.data.message || 'Preview failed';
                return;
            }
            const x=resp.data;
            importMsg.textContent=x.new+' new / '+x.already_imported+' existing / '+x.conflicts.length+' conflicts; '+x.skipped.unmatched+' unmatched, '+x.skipped.ambiguous+' ambiguous.';
            if(!x.new) return;
            if(!window.confirm('Import '+x.new+' collected amounts from '+tab+' into the WordPress VENDO Sheet Imports database? Existing amounts will not be overwritten. ESP8266 will NOT reset.')) return;
            previewBtn.disabled=true;importMsg.textContent='Importing '+x.new+' records…';
            importApi('import').done(function(reply){
                if(reply && reply.success){
                    const a=reply.data;
                    importMsg.textContent='Imported '+a.imported+' rows to WP; '+a.already_imported+' already recorded; '+a.conflicts.length+' conflicts. No ESP reset.';
                } else {
                    importMsg.textContent=reply && reply.data && reply.data.message || 'Import failed';
                }
            }).fail(function(xhr){
                importMsg.textContent=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Import failed; retry to check previously saved rows.';
            }).always(function(){previewBtn.disabled=false;});
        }).fail(function(xhr){
            importMsg.textContent=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Preview could not load.';
        }).always(function(){previewBtn.disabled=false;});
    });
    const resetPanel=el('section','afcn-batch');
    const refresh=el('button','','Preview ESP resets');
    const run=el('button','','Reset Current + Total');
    const stop=el('button','','Stop after this device');
    const summaryText=el('div','afcn-batch-summary');
    const list=el('div','afcn-batch-list');
    const select=el('input');
    select.type='checkbox';
    const all=el('label','',' Select all eligible devices');
    all.prepend(select);
    [refresh,run,stop].forEach(b=>b.type='button');
    stop.hidden=true;
    run.disabled=select.disabled=true;
    summaryText.setAttribute('aria-live','polite');
    importer.append(refresh);
    const filters=el('div','afcn-reset-tabs');
    const groups={ready:'Ready',verified:'Verified',review:'Review'};
    function filterRows(status){
        for(const row of list.children)row.hidden=row.dataset.group!==status;
        for(const tab of filters.children)tab.setAttribute('aria-pressed',String(tab.dataset.group===status));
        all.hidden=run.hidden=status!=='ready';
    }
    function resetGroups(){
        filters.replaceChildren();
        for(const [key,label] of Object.entries(groups)){
            const size=list.querySelectorAll('[data-group="'+key+'"]').length;
            const tab=el('button','',label+' ('+size+')');
            tab.type='button';tab.dataset.group=key;tab.disabled=!size;
            tab.onclick=()=>filterRows(key);filters.append(tab);
        }
        filterRows(filters.querySelector('button:enabled')?.dataset.group);
    }
    resetPanel.append(summaryText,filters,list,all,run,stop);
    let choices=[], running=false, cancelled=false, generation=0;
    function updateSelection(){
        const count=choices.filter(c=>c.box.checked).length;
        select.checked=count>0 && count===choices.length;
        select.indeterminate=count>0 && count<choices.length;
        select.disabled=running || !choices.length;
        run.disabled=running || !count;
        run.textContent='Reset Current + Total ('+count+')';
    }
    select.onchange=()=>{choices.forEach(c=>c.box.checked=select.checked);updateSelection();};
    async function request(operation,signature){
        const reply=await $.post(afcVendoSales.ajaxUrl,{action:'afcn_vendo_sheet_reset',
            nonce:afcVendoSales.nonce,operation,signature,tab:importTab.value.trim()});
        if(!reply.success) throw Error(reply.data?.message || 'Request failed');
        return reply.data;
    }
    function clearPreview(){
        generation++;refresh.disabled=false;all.hidden=run.hidden=true;choices=[];filters.replaceChildren();list.replaceChildren();updateSelection();
        summaryText.textContent='Preview the selected collection before resetting devices.';
    }
    importTab.addEventListener('input',clearPreview);
    let activeTab='';

    function statusLabel(item){
        const a=item.before;
        if(item.status==='verified') return a ? a.current+' / '+a.total+' → 0 / 0 verified' : 'Verified';
        return item.status==='ready'?'Ready':'Review required';
    }
    async function preview(){
        if(running)return;
        clearPreview();
        const id=generation;
        refresh.disabled=true;
        summaryText.textContent='Checking the directory and Original amounts…';
        try {
            const plan=await request('preview');
            if(id!==generation)return;
            if(!importTab.value.trim())activeTab=plan.tab;
            importTab.value=plan.tab;
            if(plan.tab===activeTab && enabled){
                originalCount=Object.values(plan.devices).reduce((sum,item)=>sum+item.rows.length,0);
                order=plan.entries;orderTab=plan.tab;
                cursor=order.findIndex(x=>x.number===chosenNumber)+1;
                if(enabled && !panel.classList.contains('afcn-finding') && !search.value.trim() && !amountInput.value && chosenNumber===null && document.activeElement!==collectorInput)advance();
            }
            const devices=Object.values(plan.devices);
            devices.sort((a,b)=>Number(b.status==='ready')-Number(a.status==='ready'));
            for(const item of devices){
                const row=el('label','afcn-batch-row');
                const box=el('input');box.type='checkbox';box.disabled=item.status!=='ready';
                const names=item.rows.map(r=>r.owner+' '+cashFmt.format(r.amount)).join(' + ');
                const state=el('strong','',statusLabel(item));
                const details=el('span','','#'+item.number+' · '+names);
                details.append(el('small','',item.host+' · '+[...new Set(item.rows.map(r=>r.source))].join(', ')));
                row.dataset.group=item.status;row.append(box,details,state);list.append(row);
                if(!box.disabled){choices.push({box,item,state});box.onchange=updateSelection;}
            }
            for(const issue of plan.issues){
                const warning=el('div','afcn-batch-issue',issue);
                warning.dataset.group='review';list.append(warning);
            }
            summaryText.textContent=devices.length?'':'No eligible devices found.';
            resetGroups();
            updateSelection();
        }catch(e){
            if(enabled && id===generation)setHint('Could not load the sheet. Tap the owner to search manually.',true);
            if(id===generation)summaryText.textContent=e.responseJSON?.data?.message || e.message || 'Preview failed. Check the connection.';
        }finally{if(id===generation){refresh.disabled=false;updateCard();}}
    }
    refresh.onclick=preview;
    directoryEditor(title,()=>{
        if(chosenNumber!==null){
            const key=s=>s.toLowerCase().replace(/\s+/g,'');
            const hits=afcVendoSales.owners.filter(r=>[r.owner,...r.aliases.split('|')].some(a=>key(a)===key(chosenOwner)));
            if(hits.length!==1 || hits[0].number!==chosenNumber){
                chosenNumber=null;chosenOwner='';selectedTab='';order=[];
                amountInput.disabled=true;
                setHint('Directory changed. Check the current owner before entering cash.',true);
            }
        }
        if(search.value)search.dispatchEvent(new Event('input',{bubbles:true}));
        if(!running && enabled && !refresh.disabled)preview();
    });
    stop.onclick=()=>{cancelled=true;stop.disabled=true;};
    run.onclick=async ()=>{
        const selected=choices.filter(c=>c.box.checked);
        if(!selected.length || running || !window.confirm('Permanently clear Current and Total Sales on '+selected.length+
            ' devices for '+importTab.value.trim()+'? This includes any coins since collection. Google Sheets will stay unchanged.'))return;
        filters.inert=true;
        running=batchRunning=true;cancelled=false;stop.hidden=false;stop.disabled=false;
        importTab.disabled=refresh.disabled=true;
        choices.forEach(c=>c.box.disabled=true);updateSelection();
        let done=0,verified=0;
        for(const c of selected){
            if(cancelled)break;
            summaryText.textContent='Checking '+(done+1)+' of '+selected.length+' · Keep Quick Entry open';
            c.state.textContent='Checking sheet and ESP…';
            let outcome='review';
            try{
                const result=await request('reset_both',c.item.signature);
                c.state.textContent=statusLabel(result);
                if(result.status==='verified'){verified++;outcome='verified';}
            }catch(e){
                c.state.textContent=e.responseJSON?.data?.message || 'Response lost. Check device before retrying.';
                if(e.status!==409 || !e.responseJSON)cancelled=true;
            }
            c.box.closest('label').dataset.group=outcome;
            done++;
            if(done<selected.length && !cancelled)await new Promise(resolve=>setTimeout(resolve,2100));
        }
        summaryText.textContent=verified+' verified · '+(done-verified)+' need review · '+(selected.length-done)+' stopped. Refresh preview to continue.';
        running=batchRunning=false;stop.hidden=true;importTab.disabled=refresh.disabled=false;
        choices=[];filters.inert=false;resetGroups();updateSelection();
    };
    const button=(text,action,cls='')=>{
        const b=el('button',cls,text);b.type='button';b.onclick=action;return b;
    };
    const more=el('details','afcn-more'),dots=el('summary','','•••');
    dots.setAttribute('aria-label','More Vendo tools');
    const menu=el('div','afcn-menu');
    more.append(dots,menu);
    const back=button('‹ Sales',()=>navigate(back.dataset.target),'afcn-return');
    title.prepend(back);title.append(more);
    const pages={sales:'VENDO Sales',entry:'Quick Entry',directory:'Vendo Directory',settings:'Settings',imports:'Import collections',resets:'ESP Reset Manager'};
    const sections={};
    for(const key of ['directory','imports','resets','settings']){
        menu.append(button(pages[key],()=>navigate(key)));
        sections[key]=el('section','afcn-view');sections[key].hidden=true;
        panel.append(sections[key]);
    }
    const directory=panel.querySelector('.afcn-directory');
    sections.directory.append(directory);
    const tools=[['Sales history','.afcn-vendo-history-icon'],['Offline Vendos','.afcn-vendo-offline-icon'],['Print report','[data-vendo-print]'],['Back to payments','[data-vendo-back]']];
    for(const [label,selector] of tools){
        const b=button(label,()=>{
            if(!navigate('sales'))return;
            panel.querySelector(selector)?.click();
        });
        menu.append(b);
        if(label==='Offline Vendos')more.addEventListener('toggle',()=>{
            const count=panel.querySelector('[data-offline-count]')?.textContent;
            b.textContent=(window.afcVendoOffline?.active()?'Show all Vendos':'Offline Vendos')+(count?' · '+count:'');
        });
    }
    for(const item of menu.children)item.dataset.afcNoAutoIcon='1';
    document.addEventListener('click',e=>{if(!more.contains(e.target))more.open=false;});
    more.onkeydown=e=>{if(e.key==='Escape'){more.open=false;dots.focus();}};
    const preferences=el('div','afcn-prefs');
    preferences.append(collectorLabel,optin);
    sections.settings.append(preferences,connect);
    const dateLabel=el('label','afcn-date','Collection tab');
    dateLabel.append(importTab);
    const resetNote=el('p','afcn-quick-note','Readings show Current / Total. Resetting clears both counters, including new coins.');
    sections.imports.append(importer);
    sections.resets.append(resetPanel,resetNote);
    const meta=el('div','afcn-entry-meta');
    const date=el('span'),sync=el('span');
    meta.append(date,sync);
    const progress=el('progress','afcn-progress');
    progress.setAttribute('aria-label','Matched owners collected');
    let originalCount=0;
    const owner=button('',()=>findOwner(),'afcn-owner');
    owner.title='Choose another owner';
    const number=el('small'),name=el('strong'),location=el('span');
    owner.append(number,name,location);
    const actions=el('div','afcn-entry-actions');
    const save=button('Save & Next →',()=>submitAmount(false),'afcn-next');
    skip.textContent='Skip';skip.title='Ctrl + Enter';
    skip.className='afcn-skip';
    actions.append(skip,save);
    const next=el('div','afcn-upcoming');
    const pref=button('',()=>navigate('settings'),'afcn-auto');
    pref.dataset.afcNoAutoIcon='1';
    const log=el('details','afcn-entry-log'),logHeading=el('summary');
    logHeading.append(summary);log.append(logHeading,resultList);
    inputLabel.replaceChildren(el('span','','₱'),amountInput);
    amountInput.placeholder='0.00';amountInput.inputMode='decimal';amountInput.enterKeyHint='next';
    amountInput.setAttribute('aria-label','Cash amount in pesos');
    root.append(meta,progress,owner,inputLabel,hint,actions,next,pref,log);

    panel.insertBefore(root,panel.querySelector('[data-vendo-results]'));
    function findOwner(){
        panel.classList.toggle('afcn-finding');
        if(panel.classList.contains('afcn-finding')){search.focus();search.select();}
        else amountInput.focus();
    }
    updateCard=()=>{
        const record=afcVendoSales.owners.find(r=>r.number===chosenNumber);
        const upcoming=order.slice(cursor).find(r=>!queue.some(x=>x.number===r.number));
        const complete=originalCount+order.filter(r=>queue.some(q=>q.number===r.number && q.tab===orderTab && ['synced','reset_complete','reset_pending','resetting','reset_review'].includes(q.state))).length;
        progress.hidden=!orderTab;
        progress.max=Math.max(1,originalCount+order.length);
        progress.value=complete;
        date.textContent=orderTab?orderTab+' · '+complete+'/'+progress.max:'Current collection';
        sync.textContent=sheetConnected?'● Sheet connected':'Check connection';
        sync.classList.toggle('is-disconnected',!sheetConnected);
        number.textContent=record?'#'+chosenNumber:chosenNumber===null?'':'#'+chosenNumber;
        name.textContent=chosenOwner || (refresh.disabled?'Loading owners…':'Choose owner');
        location.textContent=record?.location || '';
        save.disabled=skip.disabled=chosenNumber===null;
        next.textContent=upcoming?'Next · #'+upcoming.number+' '+upcoming.owner:'';
        pref.textContent='Auto-reset ESP: '+(autoReset?'On':'Off')+' · Settings ›';
        pref.classList.toggle('is-enabled',autoReset);
        log.classList.toggle('has-error',queue.some(x=>['error','check','sheet_error','reset_review'].includes(x.state)));
    };
    resetCheck.addEventListener('change',updateCard);
    function navigate(view){
        more.open=false;
        if(running && view!=='resets'){summaryText.textContent='Stop the batch before leaving this screen.';return false;}
        const returnToEntry=enabled && view!=='sales' && view!=='entry';
        back.dataset.target=returnToEntry?'entry':'sales';
        back.textContent=returnToEntry?'‹ Entry':'‹ Sales';
        enabled=view==='entry';
        panel.dataset.workspace=view;
        panel.classList.remove('afcn-finding');
        root.hidden=!enabled;back.hidden=view==='sales';toggle.hidden=enabled;
        title.querySelector('h2').textContent=pages[view];
        for(const [key,section] of Object.entries(sections))section.hidden=key!==view;
        directory.open=view==='directory';
        if(view==='imports'||view==='resets'){
            sections[view].prepend(importer);
            importer.prepend(dateLabel);
            previewBtn.hidden=importMsg.hidden=view!=='imports';
            refresh.hidden=view!=='resets';
            if(!running && !refresh.disabled && (view==='resets'||!importTab.value))preview();
        }
        if(enabled){
            importTab.value='';
            search.value='';search.dispatchEvent(new Event('input',{bubbles:true}));
            if(!running)preview();
            updateCard();
            if(chosenNumber!==null)amountInput.focus({preventScroll:true});
            drain();drainSheet();drainReset();
        }
        return true;
    }
    search.addEventListener('keydown',searchEnter,true);
    search.addEventListener('keydown',e=>{if(enabled && e.key==='Escape')panel.classList.remove('afcn-finding');});
    amountInput.addEventListener('keydown',amountEnter);
    showSettings=()=>navigate('settings');
    toggle.onclick=()=>navigate('entry');
    navigate('sales');
    updateCard();
    // Allow clicking the matching search row when owner names are not unique.
    panel.querySelector('[data-vendo-results]').addEventListener('click',function(e) {
        if (!enabled) return;
        const btn=e.target.closest('[data-vendo-number]');
        if (!btn) return;
        e.stopImmediatePropagation();
        const name=(btn.querySelector('strong') && btn.querySelector('strong').textContent || '').replace(/^#\d+\s*·\s*/,'');
        choose(Number(btn.dataset.vendoNumber),name);
    },true);
    restore(); renderQueue();
    return true;
}
$(function() {
    if(setup())return;
    const observer=new MutationObserver(function(){if(setup())observer.disconnect();});
    observer.observe(document.body,{childList:true,subtree:true});
    window.setTimeout(function(){observer.disconnect();},15000);
});
window.addEventListener('beforeunload',function(e) {
    if(batchRunning || queue.some(x => x.state === 'pending' || x.state === 'sending' || x.state === 'sheet_syncing' || x.state === 'resetting')) {
        e.preventDefault();e.returnValue='';
    }
});
})(jQuery);
