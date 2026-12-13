(function ($) {
 'use strict';
 if (!window.afcVendoSales) return;
 const cfg = window.afcVendoSales;
 function money(cents) { return cents === null || cents === undefined ? '—' : new Intl.NumberFormat('en-PH', {style:'currency',currency:'PHP',maximumFractionDigits:2}).format(cents / 100); }
 function boot() {
  const panel = document.getElementById('afc-vendo-panel');
  if (!panel) return false;
  if (panel.querySelector('[data-vendo-history]')) return true;
  const details = document.createElement('details');
  details.className = 'afcn-vendo-history'; details.dataset.vendoHistory = '1';
  details.innerHTML = '<summary>Sales history</summary><div class="afcn-vh-body">' +
   '<p>Saved counter readings and recorded increases since tracking began. Opening balances are excluded from increases. Router resets and missed captures can leave gaps; these are observations, not a complete transaction ledger.</p>' +
   '<form class="afcn-vh-filters"><label>Vendo number<input name="number" inputmode="numeric" pattern="[0-9]{1,3}" placeholder="Blank = All Vendos" list="afcn-vh-owners"></label><datalist id="afcn-vh-owners"></datalist>' +
   '<label>From<input type="date" name="from" required></label><label>To<input type="date" name="to" required></label>' +
   '<label>Group by<select name="group"><option value="day">Day</option><option value="month">Calendar month</option></select></label>' +
   '<button type="submit">View history</button><button type="button" data-capture>Save snapshot now</button></form>' +
   '<p data-status role="status"></p><div data-summary class="afcn-vh-summary"></div><div data-report class="afcn-vh-report"></div>' +
   '<p class="afcn-vh-note">All Vendos uses the router’s combined counters, not a sum of individual rows. Aliases such as 435 and 35 share one history. Automatic snapshots run every five minutes through WordPress; the computer must stay on, and WordPress needs traffic or a server scheduler.</p></div>';
  panel.appendChild(details);
  // Use a compact chart icon in the VENDO header instead of an extra
  // full-width Sales History bar below search results.
  const toolbar = panel.querySelector('.afc-vendo-heading');
  const back = toolbar && toolbar.querySelector('[data-vendo-back]');
  const historyButton = document.createElement('button');
  historyButton.type = 'button';
  historyButton.className = 'afcn-vendo-history-icon';
  historyButton.title = 'Sales history';
  historyButton.setAttribute('aria-label', 'Sales history');
  historyButton.setAttribute('aria-controls', 'afcn-vendo-history-content');
  historyButton.setAttribute('aria-expanded', 'false');
  historyButton.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 16 4-5 4 3 5-7"/></svg>';
  details.id = 'afcn-vendo-history-content';
  const controls = document.createElement('span');
  controls.className = 'afcn-vendo-heading-actions';
  const offlineButton = document.createElement('button');
  offlineButton.type = 'button';
  offlineButton.className = 'afcn-vendo-offline-icon';
  offlineButton.setAttribute('aria-label','Show offline Vendos');
  offlineButton.setAttribute('aria-pressed','false');
  offlineButton.title = 'Show offline Vendos';
  offlineButton.innerHTML = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 8c5-4 15-4 20 0M5 12c4-3 10-3 14 0M9 16c2-1.5 4-1.5 6 0M12 20h.01M3 3l18 18"/></svg><span data-offline-count>—</span>';
  const refreshOffline = () => {
   const manager = window.afcVendoOffline;
   const count = manager ? manager.count() : null;
   const selected = manager && manager.active();
   offlineButton.querySelector('[data-offline-count]').textContent = count === null ? '—' : String(count);
   offlineButton.classList.toggle('is-active', !!selected);
   offlineButton.setAttribute('aria-pressed', selected ? 'true' : 'false');
   offlineButton.title = count === null ? 'Netwatch status unavailable' : count + ' Vendos offline';
  };
  offlineButton.addEventListener('click', () => { if (window.afcVendoOffline) window.afcVendoOffline.toggle(); });
  window.addEventListener('afc:vendo-offline-change', refreshOffline);
  controls.append(historyButton);
  controls.append(offlineButton);
  refreshOffline();
  if (back) controls.append(back);
  if (toolbar) toolbar.append(controls);
  historyButton.addEventListener('click', () => {
   details.open = !details.open;
   historyButton.setAttribute('aria-expanded', details.open ? 'true' : 'false');
   historyButton.classList.toggle('is-active', details.open);
   if (details.open) details.scrollIntoView({behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',block:'nearest'});
  });
  const form = details.querySelector('form');
  const today = cfg.historyToday;
  form.elements.from.value = today.slice(0,7) + '-01'; form.elements.to.value = today;
  const list = details.querySelector('datalist');
  (cfg.owners || []).forEach(item => { const option = document.createElement('option'); option.value = item.number; option.label = item.owner + (item.location ? ' · ' + item.location : ''); list.append(option); });
  const status = details.querySelector('[data-status]');
  const summary = details.querySelector('[data-summary]');
  const report = details.querySelector('[data-report]');
  let serial = 0;
  function error(xhr) { return xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'History request failed. Existing records are preserved.'; }
  function load() {
   if (!form.reportValidity()) return;
   const token = ++serial;
   status.textContent = 'Reading saved history…'; summary.replaceChildren(); report.replaceChildren();
   $.post(cfg.ajaxUrl, {action:'afcn_vendo_history',nonce:cfg.nonce,number:form.elements.number.value.trim() || 'total',from:form.elements.from.value,to:form.elements.to.value,group:form.elements.group.value})
    .done(reply => {
     if (token !== serial) return;
     if (!reply || !reply.success) { status.textContent = reply && reply.data && reply.data.message || 'Could not read history.'; return; }
     const d = reply.data;
     const last = d.status.last_success ? new Date(d.status.last_success * 1000).toLocaleString('en-PH', {timeZone:d.timezone}) : 'No successful capture yet';
     status.textContent = (d.stale ? 'Capture overdue. ' : '') + 'Last saved: ' + last + ' · ' + d.timezone + (d.status.sources ? ' · ' + d.status.sources + ' counter sources' : '') + (d.status.invalid ? ' · ' + d.status.invalid + ' nonnumeric counters skipped' : '') + (d.status.error ? ' · ' + d.status.error : '');
     summary.textContent = 'Range recorded increase: ' + (d.days_recorded ? money(d.range_cents) : '—') + ' · Total recorded increase since ' + (d.first_day || 'tracking starts') + ': ' + (d.first_day ? money(d.all_time_cents) : '—') + ' · ' + d.days_recorded + '/' + d.days_requested + ' days have observations. Missing days are not zero sales.';
     if (!d.rows.length) { report.textContent = 'No saved readings for this selection. Earlier history cannot be reconstructed from today’s counters.'; return; }
     const table = document.createElement('table');
     const head = table.createTHead().insertRow();
     ['Period','Recorded increase','Last daily counter','Last monthly counter','Coverage'].forEach(text => { const th = document.createElement('th'); th.textContent=text; th.scope='col'; head.append(th); });
     const body = table.createTBody();
     d.rows.forEach(row => {
      const notes = [];
      if (row.flags & 1) notes.push('Opening balance excluded');
      if (row.flags & 2) notes.push('Capture gap');
      if (row.flags & 4) notes.push('Reset/correction: interval excluded');
      if (row.flags & 8) notes.push('Cross-midnight interval assigned here');
      if (row.flags & 16) notes.push('Partial counter data');
      notes.push(row.samples + ' observations');
      if (form.elements.group.value === 'month') notes.push(row.days + ' observed days');
      const tr = body.insertRow();
      [row.period,money(row.increase_cents),money(row.daily),money(row.monthly),notes.join(' · ')].forEach(text => { tr.insertCell().textContent=text; });
     });
     report.append(table);
    }).fail(xhr => { if (token === serial) status.textContent = error(xhr); });
  }
  form.addEventListener('submit', event => { event.preventDefault(); load(); });
  details.addEventListener('toggle', () => {
   historyButton.setAttribute('aria-expanded', details.open ? 'true' : 'false');
   historyButton.classList.toggle('is-active', details.open);
   if (details.open) load();
  });
  const capture = details.querySelector('[data-capture]');
  capture.addEventListener('click', () => {
   ++serial; capture.disabled = true; status.textContent = 'Saving a fresh router snapshot…';
   $.post(cfg.ajaxUrl, {action:'afcn_vendo_capture',nonce:cfg.nonce}).done(reply => {
    if (reply && reply.success) load();
    else status.textContent = reply && reply.data && reply.data.message || 'Capture failed; previous history is safe.';
   }).fail(xhr => { status.textContent=error(xhr); }).always(() => { capture.disabled=false; });
  });
  return true;
 }
 if (!boot()) { const observer = new MutationObserver(() => { if (boot()) observer.disconnect(); }); observer.observe(document.body,{childList:true,subtree:true}); setTimeout(() => observer.disconnect(),15000); }
})(jQuery);
