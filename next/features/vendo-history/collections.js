(function($) {
    'use strict';
    if (!window.afcVendoSales) return;

    function money(cents) {
        return cents === null || cents === undefined ? 'Unavailable' :
            new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'}).format(Number(cents) / 100);
    }
    function api(operation, number, fields) {
        return $.post(afcVendoSales.ajaxUrl, Object.assign({
            action:'afcn_vendo_collection', nonce:afcVendoSales.nonce,
            operation:operation, number:number
        }, fields || {}));
    }
    function element(tag, className, value) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (value !== undefined) node.textContent = value;
        return node;
    }
    function feedback(node, text, error) {
        node.textContent = text || '';
        node.classList.toggle('is-error', !!error);
    }
    function difference(cash, expected) {
        if (cash === '' || !/^\d+(?:\.\d{0,2})?$/.test(cash) || expected == null) return '—';
        const cents = Math.round(Number(cash) * 100) - Number(expected);
        return (cents > 0 ? '+' : cents < 0 ? '−' : '') + money(Math.abs(cents)) +
            (cents < 0 ? ' short' : cents > 0 ? ' over' : ' matched');
    }
    function newRequestId() {
        if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
        return 'request-' + Date.now() + '-' + Math.random().toString(36).slice(2);
    }

    function mount(target, number) {
        if (!target || target.querySelector('.afc-collection-root')) return;
        const root = element('section', 'afc-collection-root');
        const bar = element('div', 'afc-collection-bar');
        const open = element('button', 'afc-collection-open', 'Record Monthly Collection');
        open.type = 'button';
        const historyBtn = element('button', 'afc-collection-history-btn', 'History');
        historyBtn.type = 'button';
        bar.append(open, historyBtn);
        root.appendChild(bar);
        const content = element('div', 'afc-collection-content');
        content.hidden = true;
        root.appendChild(content);
        target.appendChild(root);

        historyBtn.addEventListener('click', function() {
            content.hidden = false;
            content.replaceChildren(element('p', 'afc-collection-message', 'Loading collection history…'));
            api('history', number).done(function(r) {
                if (!r || !r.success) {
                    content.textContent = r && r.data && r.data.message || 'Could not load collection history.';
                    return;
                }
                content.replaceChildren();
                const title = element('strong', '', 'Previous collections for Vendo #' + number);
                content.appendChild(title);
                const rows = r.data && r.data.items || [];
                if (!rows.length) { content.appendChild(element('p', 'afc-collection-message', 'No recorded collections yet.')); return; }
                const list = element('div', 'afc-collection-history');
                rows.forEach(function(item) {
                    const card = element('div', 'afc-collection-history-item');
                    card.appendChild(element('strong', '', item.collected_at + ' · ' + item.collector));
                    card.appendChild(element('span', '', 'Actual ' + money(item.actual_cents) +
                        ' · MikroTik ' + money(item.mikrotik_cents) +
                        ' · ESP8266 ' + money(item.juanfi_cents)));
                    card.appendChild(element('small', '', 'Cash vs MikroTik: ' +
                        difference(String(Number(item.actual_cents) / 100), item.mikrotik_cents) +
                        (item.notes ? ' · ' + item.notes : '')));
                    list.appendChild(card);
                });
                content.appendChild(list);
            }).fail(function() { content.textContent = 'Could not load collection history.'; });
        });

        open.addEventListener('click', function() {
            content.hidden = false;
            content.replaceChildren();
            const title = element('h4', '', 'Record collection · Vendo #' + number);
            const status = element('p', 'afc-collection-message', 'Reading current counters…');
            const readings = element('div', 'afc-collection-readings');
            const mk = element('div', '', 'MikroTik Monthly: —');
            const esp = element('div', '', 'ESP8266 Current: —');
            readings.append(mk, esp);
            const form = element('form', 'afc-collection-form');
            const collectorLabel = element('label', '', 'Collected by');
            const collector = element('input');
            collector.type = 'text';
            collector.required = true;
            collector.maxLength = 120;
            collector.placeholder = 'Employee name';
            collectorLabel.appendChild(collector);
            const cashLabel = element('label', '', 'Actual cash collected (₱)');
            const actual = element('input');
            actual.type = 'number';
            actual.required = true;
            actual.min = '0';
            actual.max = '999999999';
            actual.step = '0.01';
            actual.placeholder = '0.00';
            cashLabel.appendChild(actual);
            const notesLabel = element('label', '', 'Notes (optional)');
            const notes = element('textarea');
            notes.rows = 2;
            notes.maxLength = 1000;
            notesLabel.appendChild(notes);
            const diffMk = element('p', 'afc-collection-difference', 'Cash vs MikroTik: —');
            const diffEsp = element('p', 'afc-collection-difference', 'Cash vs ESP8266: —');
            const submit = element('button', 'afc-collection-submit', 'Save Collection (no reset)');
            submit.type = 'submit';
            submit.disabled = true;
            form.append(collectorLabel, cashLabel, notesLabel, diffMk, diffEsp, submit);
            content.append(title, status, readings, form);
            let snapshot = null;
            let requestId = newRequestId();
            function updateDiff() {
                diffMk.textContent = 'Cash vs MikroTik: ' + difference(actual.value, snapshot && snapshot.mikrotik_cents);
                diffEsp.textContent = 'Cash vs ESP8266: ' + difference(actual.value, snapshot && snapshot.juanfi_cents);
            }
            actual.addEventListener('input', updateDiff);
            api('preview', number).done(function(r) {
                if (!r || !r.success) {
                    feedback(status, r && r.data && r.data.message || 'Unable to read current counters.', true);
                    return;
                }
                snapshot = r.data;
                mk.textContent = 'MikroTik Monthly: ' + money(snapshot.mikrotik_cents);
                esp.textContent = 'ESP8266 Current: ' + money(snapshot.juanfi_cents);
                feedback(status, 'Preview · ' + snapshot.captured_at +
                    (snapshot.juanfi_status !== 'ok' ? ' · ESP8266 unavailable; collection can still be recorded.' : '') +
                    ' · The amounts are refreshed when saved.', false);
                submit.disabled = false;
                updateDiff();
            }).fail(function() { feedback(status, 'Could not read MikroTik monthly counter.', true); });

            form.addEventListener('submit', function(event) {
                event.preventDefault();
                if (!snapshot || submit.disabled) return;
                if (!collector.value.trim()) return;
                if (!window.confirm('Save this collection for Vendo #' + number + '? This will NOT reset any counter.')) return;
                submit.disabled = true;
                feedback(status, 'Saving collection with fresh counter readings…', false);
                api('save', number, {
                    request_id:requestId,
                    collector:collector.value.trim(),
                    actual:actual.value,
                    notes:notes.value
                }).done(function(r) {
                    if (!r || !r.success) {
                        feedback(status, r && r.data && r.data.message || 'Collection was not saved.', true);
                        submit.disabled = false;
                        return;
                    }
                    const row = r.data;
                    feedback(status, 'Collection #' + row.id + ' saved. No MikroTik or ESP8266 counters were reset.', false);
                    if (row.snapshot) {
                        snapshot = row.snapshot;
                        mk.textContent = 'MikroTik Monthly at save: ' + money(snapshot.mikrotik_cents);
                        esp.textContent = 'ESP8266 Current at save: ' + money(snapshot.juanfi_cents);
                        updateDiff();
                    }
                    form.querySelectorAll('input,textarea').forEach(function(node) { node.disabled = true; });
                    submit.textContent = 'Saved';
                }).fail(function() {
                    feedback(status, 'Network error. Check History before trying again to avoid duplicate collections.', true);
                    submit.disabled = false;
                });
            });
        });
    }
    window.afcVendoCollections = {mount:mount};
})(jQuery);
