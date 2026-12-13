(function ($) {
 'use strict';
 if (!window.afcVendoSales) return;
 const cfg = window.afcVendoSales;
 const money = cents => cents === null || cents === undefined ? '—' : new Intl.NumberFormat('en-PH', {
  style:'currency', currency:'PHP', maximumFractionDigits:2
 }).format(Number(cents)/100);
 const ownerDirectory = Array.isArray(cfg.owners) ? cfg.owners : [];
 let sequence = 0;
 function canonical(number) {
  const n = Number(number);
  return n >= 400 && n <= 499 ? n-400 : n;
 }
 function names() {
  const groups = new Map();
  ownerDirectory.forEach(item=>{
   const n=Number(item.number);
   if (!Number.isInteger(n) || n<0 || n>999) return;
   const script=canonical(n);
   if(!groups.has(script))groups.set(script,{number:script,aliases:[],owners:[],locations:[]});
   const group=groups.get(script);
   if(!group.aliases.includes(n))group.aliases.push(n);
   const owner=(item.owner||'').trim(),location=(item.location||'').trim();
   if(owner && owner!=='---' && !group.owners.includes(owner))group.owners.push(owner);
   if(location && !group.locations.includes(location))group.locations.push(location);
  });
  return groups;
 }
 function el(tag,className,content) {
  const node=document.createElement(tag);
  if(className)node.className=className;
  if(content!==undefined)node.textContent=String(content);
  return node;
 }
 function mount() {
  const panel=document.getElementById('afc-vendo-panel');
  const actions=panel && panel.querySelector('.afcn-vendo-heading-actions');
  if(!actions)return false;
  if(actions.querySelector('[data-vendo-print]'))return true;
  const button=el('button','afc-vendo-print-button');
  button.type='button';
  button.title='Print sales for the selected range';
  button.setAttribute('aria-label','Print all Vendo sales for selected range');
  button.dataset.vendoPrint='1';
  button.innerHTML='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/><path d="M18 12h.01"/></svg>';
  actions.appendChild(button);
  const modal=document.createElement('dialog');
  modal.className='afc-vendo-print-dialog';
  modal.setAttribute('aria-label','Vendo sales print preview');
  modal.innerHTML='<div class="afc-vendo-print-shell">'+
   '<div class="afc-vendo-print-actions"><strong>Print Preview</strong><span class="afc-vendo-print-action-buttons"><button type="button" data-vendo-confirm-print disabled>Print</button><button type="button" data-vendo-print-close>Close</button></span></div>'+
   '<div class="afc-vendo-print-content"><h2>VENDO Sales Report</h2><p class="afc-vendo-print-period" data-vendo-print-period></p>'+
   '<div class="afc-vendo-print-summary" data-vendo-print-summary></div><p data-vendo-print-message role="status"></p>'+
   '<div class="afc-vendo-print-table-wrap"><table><thead></thead><tbody></tbody></table></div>'+
   '<p class="afc-vendo-print-note" data-vendo-print-note></p></div></div>';
  document.body.appendChild(modal);
  const content=modal.querySelector('.afc-vendo-print-content');
  const summary=modal.querySelector('[data-vendo-print-summary]');
  const notice=modal.querySelector('[data-vendo-print-message]');
  const period=modal.querySelector('[data-vendo-print-period]');
  const note=modal.querySelector('[data-vendo-print-note]');
  const table=modal.querySelector('table');
  const print=modal.querySelector('[data-vendo-confirm-print]');
  const close=modal.querySelector('[data-vendo-print-close]');
  function dismiss(){sequence++;if(modal.open)modal.close();}
  close.addEventListener('click',dismiss);
  modal.addEventListener('cancel',()=>{sequence++;});
  print.addEventListener('click',()=>{if(!print.disabled)window.print();});
  function addText(parent,tag,className,value) {
   const item=el(tag,className,value);parent.appendChild(item);return item;
  }
  function render(data,selected) {
   const live=selected.mode==='live';
   const combined=data.total||{};
   const count=live?null:Number(data.days_requested)||0;
   const observed=live?null:Number(combined.days_recorded)||0;
   const isPartial=!live && (observed<count || Number(combined.flags||0)!==0 || data.stale);
   period.textContent=live?'Current router counters · '+new Date(Number(data.captured_at)*1000).toLocaleString('en-PH',{timeZone:data.timezone||'Asia/Manila'}):selected.name+' · '+selected.from+' to '+selected.to;
   summary.replaceChildren();
   const totalLabel=live?'All Daily / All Monthly':'Saved sales · All Vendos';
   const value=live?money(combined.daily)+' / '+money(combined.monthly):observed?money(combined.increase_cents):'—';
   const block=el('div','afc-vendo-print-total');
   addText(block,'span','',totalLabel);
   addText(block,'strong','',value);
   summary.append(block);
   if(!live){
    const coverage=el('div','afc-vendo-print-coverage');
    addText(coverage,'span','','Days with saved readings');
    addText(coverage,'strong','',observed+' of '+count);
    summary.append(coverage);
   }
   const directory=names();
   const reported=new Map((data.vendos||[]).map(item=>[Number(item.number),item]));
   reported.forEach((_,number)=>{
    if(!directory.has(number))directory.set(number,{number:number,aliases:[number],owners:[],locations:[]});
   });
   const all=Array.from(directory.values()).sort((a,b)=>a.number-b.number);
   const head=table.tHead,body=table.tBodies[0];
   head.replaceChildren();body.replaceChildren();
   const hr=head.insertRow();
   (live?['Vendo','Owner / Location','Daily Coins','Monthly Coins']:['Vendo','Owner / Location','Saved Sales','Days Saved','Note']).forEach(label=>{const th=el('th','',label);th.scope='col';hr.append(th);});
   all.forEach(item=>{
    const row=body.insertRow();
    const dataRow=reported.get(item.number);
    const label=item.aliases.slice().sort((a,b)=>a-b).join(' / ');
    const owner=item.owners.join(', ') || 'Unknown owner';
    const location=item.locations.join(', ');
    const cells=live?
      [label,owner+(location?' · '+location:''),dataRow?money(dataRow.daily_cents):'—',dataRow?money(dataRow.monthly_cents):'—']:
      [label,owner+(location?' · '+location:''),dataRow?money(dataRow.increase_cents):'—',
       dataRow?dataRow.days_recorded+' / '+count:'0 / '+count,
       !dataRow?'No saved readings':dataRow.days_recorded<count || Number(dataRow.flags||0)?'Partial':'Recorded'];
    cells.forEach((value,i)=>{const td=row.insertCell();td.textContent=value;if(i>1)td.className='afc-vendo-print-number';});
   });
   notice.textContent='';
   note.textContent=live?
    'Live numbers are current MikroTik counters, not historical transactions. Missing or invalid readings are shown as —.':
    'Saved sales are only increases observed since tracking began. '+(isPartial?'PARTIAL HISTORY: earlier sales or missed readings are not included. ':'')+'Missing days are not zero sales. Opening balances and uncertain router resets are excluded. All Vendos uses the router combined counter, not the sum of the individual rows.';
   print.disabled=false;
  }
  button.addEventListener('click',()=>{
   const selected=typeof window.afcVendoCurrentPrintRange==='function'?window.afcVendoCurrentPrintRange():{mode:'live',name:'Live Sales'};
   const token=++sequence;
   print.disabled=true;
   summary.replaceChildren();
   table.tHead.replaceChildren();table.tBodies[0].replaceChildren();
   period.textContent=selected.mode==='live'?'Live Sales':selected.name+' · '+selected.from+' to '+selected.to;
   note.textContent='';
   notice.textContent='Preparing all Vendo sales…';
   modal.showModal();
   const payload={action:'afcn_vendo_print',nonce:cfg.nonce,mode:selected.mode};
   if(selected.mode==='history'){payload.from=selected.from;payload.to=selected.to;}
   $.post(cfg.ajaxUrl,payload).done(response=>{
    if(token!==sequence || !modal.open)return;
    if(!response || !response.success){notice.textContent=response&&response.data&&response.data.message||'Report unavailable.';return;}
    render(response.data||{},selected);
   }).fail(xhr=>{
    if(token!==sequence || !modal.open)return;
    notice.textContent=xhr.responseJSON&&xhr.responseJSON.data&&xhr.responseJSON.data.message||'Could not load report. No records were changed.';
   });
  });
  return true;
 }
 if(!mount()){
  const observer=new MutationObserver(()=>{if(mount())observer.disconnect();});
  observer.observe(document.body,{childList:true,subtree:true});
  setTimeout(()=>observer.disconnect(),15000);
 }
})(jQuery);
