(function ($) {
 'use strict';
 if (!window.afcVendoSales) return;
 const cfg = window.afcVendoSales;
 let ranges = [];
 let selected = 'live';
 let currentId = '';
 let busy = false;
 let request = 0;
 const $post = (action, extra) => $.post(cfg.ajaxUrl, Object.assign({action:action,nonce:cfg.nonce},extra||{}));
 const money = cents => new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP',maximumFractionDigits:2}).format(cents/100);
 function cycle() {
  const now = cfg.historyToday || new Date().toISOString().slice(0,10);
  const year = Number(now.slice(0,4)), month = Number(now.slice(5,7)), day = Number(now.slice(8,10));
  let y = year, m = month;
  if (day < 15) { m--; if (m === 0) { m=12; y--; } }
  const next = m===12 ? {y:y+1,m:1} : {y:y,m:m+1};
  return {from: y+'-'+String(m).padStart(2,'0')+'-15',to:next.y+'-'+String(next.m).padStart(2,'0')+'-14'};
 }
 // Read-only selection contract for the adjacent printer icon.
 window.afcVendoCurrentPrintRange = function () {
  if (selected === 'live') return {mode:'live',name:'Live Sales'};
  if (selected === 'cycle') return Object.assign({mode:'history',name:'1 Month · 15th–14th'},cycle());
  const saved = ranges.find(item=>item.id===selected);
  return saved ? {mode:'history',name:saved.name,from:saved.from,to:saved.to} : {mode:'live',name:'Live Sales'};
 };
 function mount() {
  const panel = document.getElementById('afc-vendo-panel');
  if (!panel) return false;
  const bar = panel.querySelector('.afc-vendo-totals');
  if (!bar) return false;
  if (bar.querySelector('.afc-vendo-range-root')) return true;
  const root = document.createElement('div');
  root.className = 'afc-vendo-range-root';
  root.innerHTML =
   '<button type="button" class="afc-vendo-range-trigger" aria-expanded="false" aria-haspopup="true"><span data-range-name>Live Sales</span><span aria-hidden="true">⌄</span></button>'+
   '<div class="afc-vendo-range-menu" role="group" aria-label="Sales range" hidden></div>';
  bar.prepend(root);
  const menu = root.querySelector('.afc-vendo-range-menu');
  const trigger = root.querySelector('.afc-vendo-range-trigger');
  const dailyLabel = bar.querySelector('[data-vendo-total-daily]').previousElementSibling;
  const monthlyLabel = bar.querySelector('[data-vendo-total-monthly]').previousElementSibling;
  const daily = bar.querySelector('[data-vendo-total-daily]');
  const monthly = bar.querySelector('[data-vendo-total-monthly]');
  const message = bar.querySelector('[data-vendo-totals-info]');
  panel.dataset.afcRangeMode = 'live';
  const modal = document.createElement('dialog');
  modal.className = 'afc-vendo-range-dialog';
  modal.setAttribute('aria-label','Save a date range');
  modal.innerHTML =
    '<form method="dialog" class="afc-vendo-range-form">'+
    '<div class="afc-vendo-range-top"><h3 data-modal-title>Save date range</h3><button type="button" data-modal-close aria-label="Close">×</button></div>'+
    '<label>Name<input name="name" maxlength="60" placeholder="e.g. Christmas week" required></label>'+
    '<div class="afc-vendo-range-dates"><label>From<input type="date" name="from" required></label><label>To<input type="date" name="to" required></label></div>'+
    '<p class="afc-vendo-range-error" role="alert" data-modal-error></p>'+
    '<div class="afc-vendo-range-actions"><button type="button" data-modal-delete class="afc-vendo-range-delete" hidden>Delete</button><button type="button" data-modal-cancel>Cancel</button><button type="submit" data-modal-save>Save Range</button></div>'+
    '</form>';
  panel.append(modal);
  const form = modal.querySelector('form');
  function setMessage(text) {message.textContent=text || '';}
  function closeMenu() {menu.hidden=true;trigger.setAttribute('aria-expanded','false');}
  function openMenu() {renderMenu();menu.hidden=false;trigger.setAttribute('aria-expanded','true');}
  function updateLabels(name, live) {
   root.querySelector('[data-range-name]').textContent=name;
   dailyLabel.textContent=live?'All Daily':'Recorded Sales';
   monthlyLabel.textContent=live?'All Monthly':'Coverage';
  }
  function live() {
   selected='live'; panel.dataset.afcRangeMode='live'; updateLabels('Live Sales',true);
   daily.textContent='—'; monthly.textContent='—'; setMessage('Reading live counters…');
   window.dispatchEvent(new CustomEvent('afc:vendo-show-live'));
  }
  function historyRange(id) {
   const item=id==='cycle'?cycle():ranges.find(x=>x.id===id);
   if (!item) return live();
   selected=id;
   panel.dataset.afcRangeMode='history';
   updateLabels(id==='cycle'?'1 Month · 15th–14th':item.name,false);
   daily.textContent='…';monthly.textContent='…';setMessage('Reading saved sales…');
   const token=++request;
   $post('afcn_vendo_history',{number:'total',from:item.from,to:item.to,group:'day'}).done(reply=>{
    if(token!==request || selected!==id) return;
    if(!reply || !reply.success) {daily.textContent='—';monthly.textContent='—';setMessage(reply&&reply.data&&reply.data.message||'Cannot read saved sales.');return;}
    const d=reply.data;
    daily.textContent=d.days_recorded?money(Number(d.range_cents)||0):'—';
    monthly.textContent=d.days_recorded+'/'+d.days_requested+' days';
    const flagged=(d.rows||[]).some(x=>Number(x.flags)&(1|2|4|8|16));
    const partial=d.days_recorded<d.days_requested || flagged || d.stale;
    setMessage((partial?'Partial history · ':'')+item.from+' to '+item.to+(d.days_recorded?' · Recorded increases only':' · No saved sales yet')+(partial?' · Missing readings are not zero sales':''));
   }).fail(xhr=>{
    if(token!==request || selected!==id)return;
    daily.textContent='—';monthly.textContent='—';
    setMessage(xhr.responseJSON&&xhr.responseJSON.data&&xhr.responseJSON.data.message||'History unavailable.');
   });
  }
  function choose(id) {closeMenu(); if(id==='live')live();else if(id==='custom')openModal(null);else historyRange(id);}
  function row(label,id,editable) {
   const wrap=document.createElement('div'); wrap.className='afc-vendo-range-option';
   const button=document.createElement('button');button.type='button';button.className='afc-vendo-range-select';button.textContent=label;
   if(selected===id)button.setAttribute('aria-current','true');
   button.addEventListener('click',()=>choose(id));
   wrap.append(button);
   if(editable){
    const edit=document.createElement('button');edit.type='button';edit.className='afc-vendo-range-ellipsis';
    edit.title='Edit or delete '+label;edit.setAttribute('aria-label','Edit or delete '+label);edit.textContent='⋯';
    edit.addEventListener('click',()=>{closeMenu();openModal(ranges.find(x=>x.id===id));});wrap.append(edit);
   }
   return wrap;
  }
  function renderMenu() {
   menu.replaceChildren(row('Live Sales','live',false),row('1 Month · 15th–14th','cycle',false));
   ranges.forEach(item=>menu.append(row(item.name,item.id,true)));
   const line=document.createElement('div');line.className='afc-vendo-range-divider';menu.append(line,row('＋ Custom…','custom',false));
  }
  function openModal(item) {
   currentId=item?item.id:'';
   form.elements.name.value=item?item.name:'';
   form.elements.from.value=item?item.from:(cfg.historyToday||'');
   form.elements.to.value=item?item.to:(cfg.historyToday||'');
   modal.querySelector('[data-modal-title]').textContent=item?'Edit date range':'New date range';
   modal.querySelector('[data-modal-delete]').hidden=!item;
   modal.querySelector('[data-modal-error]').textContent='';
   if(typeof modal.showModal==='function')modal.showModal();
   else modal.setAttribute('open','');
  }
  function closeModal(){if(modal.close)modal.close();else modal.removeAttribute('open');}
  function modalBusy(value){busy=value;modal.querySelectorAll('button,input').forEach(el=>{el.disabled=value;});}
  function submit(operation) {
   if(busy)return;
   const args={operation:operation,id:currentId};
   if(operation==='save'){
    args.name=form.elements.name.value.trim();args.from=form.elements.from.value;args.to=form.elements.to.value;
    if(!args.name||!args.from||!args.to||args.from>args.to){modal.querySelector('[data-modal-error]').textContent='Enter a name and choose valid dates.';return;}
   }
   modalBusy(true);modal.querySelector('[data-modal-error]').textContent='';
   $post('afcn_vendo_ranges',args).done(reply=>{
    if(!reply||!reply.success){modal.querySelector('[data-modal-error]').textContent=reply&&reply.data&&reply.data.message||'Could not save this range.';return;}
    ranges=reply.data.items||[];
    const wasSelected=selected===currentId;
    closeModal();renderMenu();
    if(operation==='delete'){if(wasSelected)live();}
    else historyRange(reply.data.saved_id);
   }).fail(xhr=>{modal.querySelector('[data-modal-error]').textContent=xhr.responseJSON&&xhr.responseJSON.data&&xhr.responseJSON.data.message||'Could not save this range.';}).always(()=>modalBusy(false));
  }
  form.addEventListener('submit',event=>{event.preventDefault();submit('save');});
  modal.querySelector('[data-modal-delete]').addEventListener('click',()=>{if(window.confirm('Delete this saved date range? Saved sales data will stay.'))submit('delete');});
  modal.querySelector('[data-modal-close]').addEventListener('click',closeModal);
  modal.querySelector('[data-modal-cancel]').addEventListener('click',closeModal);
  trigger.addEventListener('click',()=>menu.hidden?openMenu():closeMenu());
  document.addEventListener('click',event=>{if(!root.contains(event.target))closeMenu();});
  document.addEventListener('keydown',event=>{if(event.key==='Escape')closeMenu();});
  $post('afcn_vendo_ranges',{operation:'list'}).done(reply=>{if(reply&&reply.success){ranges=reply.data.items||[];renderMenu();}});
  return true;
 }
 if(!mount()){
  const observer=new MutationObserver(()=>{if(mount())observer.disconnect();});
  observer.observe(document.body,{childList:true,subtree:true});
  setTimeout(()=>observer.disconnect(),15000);
 }
})(jQuery);
