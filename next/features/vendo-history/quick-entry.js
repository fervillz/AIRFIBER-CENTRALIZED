(function($) {
'use strict';
if (!window.afcVendoSales) return;
const STORAGE_KEY = 'afcn_vendo_quick_queue_v1';
const MAX_QUEUE = 300;
let enabled = false, busy = false, sheetBusy = false, sheetConnected = false, queue = [], search, panel, root, resultList, amountInput, hint, collectorInput, summary, connectInfo;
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
        queue.forEach(x => { if (x.state === 'sending') x.state = 'check'; if (x.state === 'sheet_syncing') x.state = 'sheet_pending'; if (x.state === 'saved' && x.wpId) x.state = 'sheet_pending'; });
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
    const pending = queue.filter(x => ['pending','sending','sheet_pending','sheet_syncing'].includes(x.state)).length;
    const synced = queue.filter(x => x.state === 'synced').length;
    const errors = queue.filter(x => ['error','check','sheet_error'].includes(x.state)).length;
    summary.textContent = pending + ' pending · ' + synced + ' Sheet synced · ' + errors + ' need attention';
    queue.slice(-12).reverse().forEach(x => {
        const row = el('div','afcn-quick-log-item');
        const state = x.state === 'synced' ? 'WP + Google Sheet saved (no reset)' :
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
    sheetApi('sync',{collection_id:next.wpId}).done(function(reply) {
        if(reply && reply.success && reply.data && reply.data.verified) {
            next.state='synced';next.tab=reply.data.tab;next.sheetRow=reply.data.row;
        } else {
            next.state='sheet_error';next.message=reply && reply.data && reply.data.message || 'Google Sheet did not confirm the value';
        }
    }).fail(function(xhr) {
        next.state='sheet_error';
        next.message=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Google connection failed';
    }).always(function(){sheetBusy=false;store();renderQueue();drainSheet();});
}
function drain() {
    if (busy || !enabled) return;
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
        busy = false; store(); renderQueue(); drain(); drainSheet();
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
        search.focus({preventScroll:true});
    }
}
let chosenNumber = null, chosenOwner = '';
function choose(number,owner) {
    chosenNumber=number; chosenOwner=owner;
    amountInput.disabled = false; amountInput.value = '';
    setHint('#' + number + ' · ' + owner + ' — enter collected cash, then press Enter.',false);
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
    const value=amountInput.value.trim();
    const collector=collectorInput.value.trim();
    if (!collector || collector.length > 120) {
        setHint('Enter the employee/collector name in the Quick Entry toolbar.',true);
        collectorInput.focus(); return;
    }
    if (!/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/.test(value)) {
        setHint('Enter a valid peso amount (up to 2 decimals).',true);
        amountInput.focus(); return;
    }
    if (queue.length >= MAX_QUEUE && queue.some(x => x.state !== 'synced')) {
        setHint('Queue is full. Resolve or finish queued items first.',true); return;
    }
    if (queue.some(x => x.number === chosenNumber && x.state !== 'error' && x.state !== 'check' && x.state !== 'sheet_error')) {
        setHint('This Vendo was already submitted in this session. Check the log to avoid a duplicate.',true); return;
    }
    const item={id:uuid(),number:chosenNumber,owner:chosenOwner,amount:value,collector:collector,
        state:'pending',addedAt:Date.now()};
    queue.push(item); store(); renderQueue();
    chosenNumber=null; chosenOwner='';
    resetToSearch();
    setHint('#' + item.number + ' ' + cashFmt.format(Number(value)) + ' queued. Search the next Vendo.',false);
    drain();
}
function setup() {
    panel=document.getElementById('afc-vendo-panel');
    search=document.getElementById('afc-vendo-search');
    if (!panel || !search || document.getElementById('afcn-quick-mode')) return !!document.getElementById('afcn-quick-mode');
    const title=panel.querySelector('.afc-vendo-heading');
    if (!title) return false;
    const toggle=el('button','afcn-quick-toggle','Quick Entry');
    toggle.id='afcn-quick-mode'; toggle.type='button'; toggle.setAttribute('aria-pressed','false');
    title.insertBefore(toggle,title.querySelector('[data-vendo-back]'));
    root=el('div','afcn-quick-root'); root.hidden=true;
    const top=el('div','afcn-quick-top');
    const collectorLabel=el('label','', 'Collected by');
    collectorInput=el('input','afcn-quick-collector');
    collectorInput.type='text'; collectorInput.maxLength=120;
    collectorInput.value=afcVendoSales.currentUser || '';
    collectorLabel.appendChild(collectorInput);
    const inputLabel=el('label','','Cash amount (₱) · Enter to queue');
    amountInput=el('input','afcn-quick-amount');
    amountInput.type='number'; amountInput.min='0'; amountInput.max='999999999'; amountInput.step='0.01';
    amountInput.disabled=true;
    inputLabel.appendChild(amountInput);
    top.append(collectorLabel,inputLabel);
    hint=el('p','afcn-quick-hint','Search an owner, press Enter, type cash, press Enter again.');
    const line=el('div','afcn-quick-queue-heading');
    summary=el('span','','0 pending · 0 WP saved');
    line.append(el('strong','', 'Collection queue'),summary);
    resultList=el('div','afcn-quick-log');
    const connect=el('div','afcn-quick-sheet-connect');
    const sheetInput=el('input','afcn-quick-sheet-url');
    sheetInput.type='url'; sheetInput.placeholder='Paste editable Vendo 2026 Google Sheet URL once';
    const connectBtn=el('button','','Connect Sheet'); connectBtn.type='button';
    connectInfo=el('small','','Checking Google Sheet connection…');
    connect.append(sheetInput,connectBtn,connectInfo);
    connectBtn.addEventListener('click',function() {
        connectBtn.disabled=true;connectInfo.textContent='Connecting…';
        sheetApi('connect',{url:sheetInput.value.trim()}).done(function(reply){
            if(reply && reply.success && reply.data && reply.data.connected){
                sheetConnected=true; connectInfo.textContent='Google Sheet connected';
                sheetInput.value='';
                queue.filter(x=>x.state==='saved').forEach(x=>x.state='sheet_pending');
                store();renderQueue();drainSheet();
            } else connectInfo.textContent=reply && reply.data && reply.data.message || 'Could not connect';
        }).fail(function(xhr){
            connectInfo.textContent=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Google connection failed';
        }).always(function(){connectBtn.disabled=false;});
    });
    sheetApi('status').done(function(reply){
        sheetConnected=!!(reply && reply.success && reply.data && reply.data.connected);
        connectInfo.textContent=sheetConnected?'Google Sheet configured':'Connect your Vendo 2026 sheet to enable sync';
        if(sheetConnected)drainSheet();
    }).fail(function(){connectInfo.textContent='Could not check Sheet connection';});
    const note=el('p','afcn-quick-note','WP record is saved first. Google Original is updated by AJAX after verification. ESP8266 reset is NOT enabled.');
    root.append(top,connect,hint,line,resultList,note);
    panel.insertBefore(root,panel.querySelector('[data-vendo-results]'));
    search.addEventListener('keydown',searchEnter,true);
    amountInput.addEventListener('keydown',amountEnter);
    toggle.addEventListener('click',function() {
        enabled=!enabled; root.hidden=!enabled; toggle.classList.toggle('is-active',enabled);
        toggle.setAttribute('aria-pressed',enabled?'true':'false');
        if(enabled){search.focus({preventScroll:true});drain();drainSheet();}
    });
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
    if(queue.some(x => x.state === 'pending' || x.state === 'sending' || x.state === 'sheet_syncing')) {
        e.preventDefault();e.returnValue='';
    }
});
})(jQuery);
