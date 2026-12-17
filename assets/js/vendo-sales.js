( function ( $ ) {
	'use strict';

	if ( ! window.afcVendoSales ) return;

	const records = Array.isArray( afcVendoSales.owners ) ? afcVendoSales.owners : [];
	let active = false;
	let requestId = 0;
	let current = null;
	const visibleSalesCache = new Map();
	const juanfiCache = new Map();
	let juanfiRequestKey = '';
	let salesBatchKey = '';
	let salesBatchRequest = 0;
	let netwatch = new Map();
	let netwatchLoaded = false;
	let netwatchError = '';
	let offlineOnly = false;
	window.afcVendoOffline = {
		count: function () { return netwatchLoaded ? Array.from(netwatch.values()).filter(function (v) { return v.status === 'down'; }).length : null; },
		active: function () { return offlineOnly; },
		toggle: function () {
			offlineOnly = !offlineOnly;
			const field = document.getElementById('afc-vendo-search');
			if (field) { if (offlineOnly) field.value = ''; renderResults(field.value); }
			window.dispatchEvent(new CustomEvent('afc:vendo-offline-change'));
		}
	};

	function numberForScript( number ) {
		const n = Number( number );
		return n >= 400 && n <= 499 ? n - 400 : n;
	}

	function findOwner( number ) {
		return records.find( function ( row ) { return Number( row.number ) === Number( number ); } ) || null;
	}

	function formatMoney( amount ) {
		return null === amount || undefined === amount ? '—' :
			new Intl.NumberFormat( 'en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 0, maximumFractionDigits: 2 } ).format( Number( amount ) );
	}

	function statusText( entry ) {
		if ( ! entry || ! entry.found ) return 'Script not found';
		if ( null === entry.amount ) return 'Script source is not a plain numeric value';
		return '';
	}

	function ensureUI() {
		const app = document.getElementById( 'afc-basic-payment-app' );
		const actions = app && app.querySelector( '.afc-ux-basic-actions' );
		if ( ! app || ! actions ) return false;
		let button = actions.querySelector( '#afc-vendo-switch' );
		if ( ! button ) {
			button = document.createElement( 'button' );
			button.id = 'afc-vendo-switch';
			button.type = 'button';
			button.className = 'afc-vendo-switch';
			button.textContent = 'VENDO';
			button.title = 'Search Vendo sales';
			button.setAttribute( 'aria-pressed', 'false' );
			const manage = actions.querySelector( '#afc-find-edit-ppp' );
			if ( manage ) {
				manage.setAttribute( 'aria-label', 'Manage PPP accounts' );
				manage.setAttribute( 'title', 'Manage PPP accounts' );
				actions.insertBefore( button, manage );
			} else {
				actions.appendChild( button );
			}
			button.addEventListener( 'click', function () { toggleMode( ! active ); } );
		}

		let panel = app.querySelector( '#afc-vendo-panel' );
		if ( ! panel ) {
			panel = document.createElement( 'section' );
			panel.id = 'afc-vendo-panel';
			panel.className = 'afc-vendo-panel';
			panel.hidden = true;
			panel.innerHTML =
				'<div class="afc-vendo-heading"><div><h2>VENDO Sales</h2></div>' +
				'<button type="button" class="afc-vendo-back" data-vendo-back>← Payments</button></div>' +
				'<label class="afc-vendo-search-label" for="afc-vendo-search">Find a Vendo by number, owner, or location</label>' +
				'<div class="afc-vendo-search-wrap"><span aria-hidden="true">⌕</span><input id="afc-vendo-search" type="search" autocomplete="off" inputmode="search" placeholder="Try 34, 334, 435, or Saldi…" />' +
				'<button type="button" data-vendo-clear>Clear</button></div>' +
				'<div class="afc-vendo-totals" aria-label="All Vendo sales totals">' +
					'<div class="afc-vendo-total" title="Live daily combined counter"><span>All Daily</span><strong data-vendo-total-daily>—</strong></div>' +
					'<div class="afc-vendo-total" title="Live monthly combined counter"><span>All Monthly</span><strong data-vendo-total-monthly>—</strong></div>' +					'<span class="afc-vendo-totals-info" data-vendo-totals-info role="status"></span>' +
				'</div>' +
				
				'<div class="afc-vendo-netwatch-info" data-vendo-netwatch-info role="status"></div>' +
				'<div class="afc-vendo-results" data-vendo-results></div>' +
				'<div class="afc-vendo-reading" data-vendo-reading aria-live="polite"></div>';
			app.appendChild( panel );
			panel.querySelector( '[data-vendo-back]' ).addEventListener( 'click', function () { toggleMode( false ); } );
			panel.querySelector( '[data-vendo-clear]' ).addEventListener( 'click', function () {
				panel.querySelector( '#afc-vendo-search' ).value = '';
				panel.querySelector( '#afc-vendo-search' ).focus();
				panel.querySelector( '[data-vendo-reading]' ).replaceChildren();
				renderResults( '' );
			} );
			panel.querySelector( '#afc-vendo-search' ).addEventListener( 'input', function () {
				requestId++;
				renderResults( this.value );
			} );
			panel.querySelector( '#afc-vendo-search' ).addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					const n = this.value.trim();
					if ( /^\d{1,3}$/.test( n ) ) {
						event.preventDefault();
						readVendo( Number( n ) );
					}
				}
			} );
			panel.querySelector( '[data-vendo-results]' ).addEventListener( 'click', function ( event ) {
				const button = event.target.closest( '[data-vendo-number]' );
				if ( button ) readVendo( Number( button.dataset.vendoNumber ) );
			} );
		}
		return true;
	}

	function toggleMode( show ) {
		const app = document.getElementById( 'afc-basic-payment-app' );
		if ( ! app || ! ensureUI() ) return;
		active = !! show;
		if ( ! active ) requestId++;
		app.classList.toggle( 'is-vendo-mode', active );
		app.querySelector( '#afc-vendo-panel' ).hidden = ! active;
		const button = app.querySelector( '#afc-vendo-switch' );
		if ( button ) {
			button.classList.toggle( 'is-active', active );
			button.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
		}
		if ( active ) {
			renderResults( app.querySelector( '#afc-vendo-search' ).value );
			readTotals();
			readNetwatch();
			app.querySelector( '#afc-vendo-search' ).focus( { preventScroll: true } );
		} else {
			const input = app.querySelector( '#afc-basic-payment-search' );
			if ( input ) input.focus( { preventScroll: true } );
		}
	}

	function renderResults( text ) {
		const panel = document.getElementById( 'afc-vendo-panel' );
		const target = panel && panel.querySelector( '[data-vendo-results]' );
		if ( ! target ) return;
		target.replaceChildren();
		const query = String( text || '' ).trim().toLowerCase();
		const statusFilter = offlineOnly ? 'down' : query === 'down' || query === 'offline' ? 'down' : query === 'up' || query === 'online' ? 'up' : '';
		if ( ! query && !statusFilter ) {
			salesBatchKey = '';
			const help = document.createElement( 'p' );
			help.className = 'afc-vendo-empty';
			help.textContent = 'Enter a Vendo number or search its owner to view sales.';
			target.appendChild( help );
			return;
		}
		let found = records.filter( function ( item ) {
			return statusFilter ? netwatch.has(Number(item.number)) && netwatch.get(Number(item.number)).status === statusFilter && ( !offlineOnly || !query || String(item.number).includes(query) || String(item.owner||'').toLowerCase().includes(query) || String(item.location||'').toLowerCase().includes(query) ) : String( item.number ).includes( query ) ||
				String( item.owner || '' ).toLowerCase().includes( query ) || String( item.aliases || '' ).toLowerCase().includes( query ) ||
				String( item.location || '' ).toLowerCase().includes( query );
		} );
		found.sort( function ( a, b ) {
			const exactA = String( a.number ) === query ? -1 : 0;
			const exactB = String( b.number ) === query ? -1 : 0;
			return exactA - exactB || a.number - b.number;
		} );
		if ( statusFilter ) {
			netwatch.forEach( function ( status, number ) {
				if ( status.status === statusFilter && (!offlineOnly || !query || String(number).includes(query)) && ! found.some( function ( item ) { return Number(item.number) === number; } ) ) {
					found.push( {number: number, owner: 'Not mapped', location: ''} );
				}
			} );
			found.sort( function ( a, b ) { return Number(a.number) - Number(b.number); } );
		}
		if ( !statusFilter && /^\d{1,3}$/.test( query ) && ! found.some( function ( x ) { return String( x.number ) === String( Number( query ) ); } ) ) {
			found.unshift( { number: Number( query ), owner: 'Not mapped', location: '' } );
		}
		if (!found.length) {
			const note = document.createElement('p');
			note.className = 'afc-vendo-empty';
			note.textContent = statusFilter && !netwatchLoaded ? 'Loading Netwatch status…' : statusFilter ? 'No matching ' + (statusFilter === 'down' ? 'offline' : 'online') + ' Vendos were reported.' : 'No matching Vendo found.';
			target.appendChild(note);
		}
		if (statusFilter && found.length > 30) {
			const count = document.createElement('p');
			count.className = 'afc-vendo-empty';
			count.textContent = 'Showing first 30 of ' + found.length + ' matching Vendos.';
			target.appendChild(count);
		}
		const visible = found.slice(0, statusFilter ? 30 : 15);
		visible.forEach( function ( item ) {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'afc-vendo-result';
			button.dataset.vendoNumber = String( item.number );
			const left = document.createElement( 'span' );
			const name = document.createElement( 'strong' );
			name.textContent = '#' + item.number + ' · ' + ( item.owner && item.owner !== '---' ? item.owner : 'Unknown owner' );
			const info = document.createElement( 'small' );
			info.textContent = ( item.location ? item.location + ' · ' : '' ) + 'Script #' + numberForScript( item.number );
			const state = netwatch.get(Number(item.number));
			const badge = document.createElement('span');
			badge.className = 'afc-vendo-state is-' + (state ? state.status : 'unknown');
			badge.textContent = !netwatchLoaded ? 'Checking…' : state && state.status === 'up' ? 'Online' : state && state.status === 'down' ? 'Offline' : 'Unknown';
			const since = document.createElement('small');
			since.className = 'afc-vendo-since';
			since.textContent = state && state.since ? 'Since: ' + state.since : '';
			left.append( name, info, badge, since );
			const amounts = document.createElement('span');
			amounts.className = 'afc-vendo-row-coins';
			const daily = document.createElement('span');
			const monthly = document.createElement('span');
			const juanfi = document.createElement('span');
			daily.className = 'afc-vendo-row-coin';
			monthly.className = 'afc-vendo-row-coin';
			juanfi.className = 'afc-vendo-row-coin';
			juanfi.dataset.vendoJuanfi = String(item.number);
			daily.dataset.vendoDaily = String(item.number);
			monthly.dataset.vendoMonthly = String(item.number);
			const dailyLabel = document.createElement('small');
			dailyLabel.textContent = 'Today’s Coins';
			const juanfiLabel = document.createElement('small');
			juanfiLabel.textContent = 'ESP8266 Current';
			const monthlyLabel = document.createElement('small');
			monthlyLabel.textContent = 'Monthly Coins';
			const dailyValue = document.createElement('strong');
			const monthlyValue = document.createElement('strong');
			const juanfiValue = document.createElement('strong');
			juanfiValue.textContent = 'Loading…';
			dailyValue.textContent = 'Loading…';
			monthlyValue.textContent = 'Loading…';
			daily.append(dailyLabel, dailyValue);
			monthly.append(monthlyLabel, monthlyValue);
			juanfi.append(juanfiLabel, juanfiValue);
			amounts.append(daily,monthly,juanfi);
			const chevron = document.createElement( 'span' );
			chevron.textContent = '›';
			button.append( left, amounts, chevron );
			target.appendChild( button );
		} );
		loadVisibleSales(visible.map(function (item) { return Number(item.number); }));
		loadJuanfi(visible.map(function (item) { return Number(item.number); }));
	}


	function paintRowSales(number, item) {
		const panel = document.getElementById('afc-vendo-panel');
		if (!panel) return;
		[['daily','data-vendo-daily'],['monthly','data-vendo-monthly']].forEach(function (part) {
			const node = panel.querySelector('[' + part[1] + '="' + number + '"] > strong');
			if (!node) return;
			const entry = item && item[part[0]];
			node.textContent = entry && entry.found && entry.amount !== null && entry.amount !== undefined ? formatMoney(entry.amount) : '—';
			node.title = entry && !entry.found ? 'Sales value not found' : entry && entry.amount === null ? 'Sales value is unavailable' : '';
		});
	}
	function loadVisibleSales(numbers) {
		if (!numbers.length || !active) return;
		numbers.forEach(function(number) {
			if (visibleSalesCache.has(number) && Date.now() - visibleSalesCache.get(number).savedAt < 20000) paintRowSales(number, visibleSalesCache.get(number).data);
		});
		const missing = numbers.filter(function(number) { return !visibleSalesCache.has(number) || Date.now() - visibleSalesCache.get(number).savedAt >= 20000; });
		if (!missing.length) return;
		const key = missing.join(',');
		if (salesBatchKey === key) return;
		salesBatchKey = key;
		const id = ++salesBatchRequest;
		$.post(afcVendoSales.ajaxUrl, {
			action: 'afc_vendo_sales_batch', nonce: afcVendoSales.nonce, numbers: missing
		}).done(function(response) {
			if (!response || !response.success) {
				const panel = document.getElementById('afc-vendo-panel');
				if (panel) panel.querySelectorAll('.afc-vendo-row-coin strong').forEach(function(el) { if (el.textContent === 'Loading…') el.textContent = 'Unavailable'; });
				return;
			}
			Object.entries(response.data && response.data.items || {}).forEach(function(pair) {
				visibleSalesCache.set(Number(pair[0]), { data: pair[1], savedAt: Date.now() });
			});
			if (active) numbers.forEach(function(number) { paintRowSales(number, visibleSalesCache.has(number) ? visibleSalesCache.get(number).data : null); });
		}).fail(function() {
			if (!active) return;
			const panel = document.getElementById('afc-vendo-panel');
			if (panel) panel.querySelectorAll('.afc-vendo-row-coin strong').forEach(function(el) { if (el.textContent === 'Loading…') el.textContent = 'Unavailable'; });
		}).always(function() {
			if (salesBatchRequest === id) salesBatchKey = '';
		});
	}


	function paintJuanfi(number, data) {
		const panel = document.getElementById('afc-vendo-panel');
		const node = panel && panel.querySelector('[data-vendo-juanfi="' + number + '"] > strong');
		if (!node) return;
		node.textContent = data && data.status === 'ok' ? formatMoney(data.current) :
			data && data.status === 'not_configured' ? 'Not configured' : 'Unavailable';
		node.title = data && data.status === 'ok' ? 'ESP8266 Current Sales (not reset automatically)' :
			data && data.status === 'not_configured' ? 'Configure shared JuanFi login in wp-config.php.' :
			'ESP8266 could not be reached or authenticated.';
	}
	function loadJuanfi(numbers) {
		if (!numbers.length || !active) return;
		// Limit private-device polling on owner/location searches. Exact searches show the requested device.
		const checked = numbers.slice(0, 6);
		numbers.slice(6).forEach(function (n) { paintJuanfi(n, { status: 'unavailable' }); });
		checked.forEach(function (n) {
			const cached = juanfiCache.get(n);
			if (cached && Date.now() - cached.savedAt < 30000) paintJuanfi(n, cached.data);
		});
		const missing = checked.filter(function (n) {
			const cached = juanfiCache.get(n);
			return !cached || Date.now() - cached.savedAt >= 30000;
		});
		if (!missing.length) return;
		const key = missing.join(',');
		if (key === juanfiRequestKey) return;
		juanfiRequestKey = key;
		$.post(afcVendoSales.ajaxUrl, {
			action: 'afc_vendo_juanfi', nonce: afcVendoSales.nonce, numbers: missing
		}).done(function (reply) {
			if (!active) return;
			const items = reply && reply.success && reply.data && reply.data.items || {};
			missing.forEach(function (n) {
				const data = items[n] || { status: 'unavailable' };
				juanfiCache.set(n, { data: data, savedAt: Date.now() });
				paintJuanfi(n, data);
			});
		}).fail(function () {
			if (!active) return;
			missing.forEach(function (n) { paintJuanfi(n, { status: 'unavailable' }); });
		}).always(function () { if (juanfiRequestKey === key) juanfiRequestKey = ''; });
	}

	function apiRequest( data ) {
		return $.post( afcVendoSales.ajaxUrl, Object.assign( {
			action: 'afc_vendo_sales', nonce: afcVendoSales.nonce
		}, data ) );
	}

	function readNetwatch() {
		const panel = document.getElementById('afc-vendo-panel');
		if (!panel || !active) return;
		const info = panel.querySelector('[data-vendo-netwatch-info]');
		if (info) info.textContent = 'Checking Vendo Netwatch status…';
		$.post(afcVendoSales.ajaxUrl, {action: 'afc_vendo_netwatch', nonce: afcVendoSales.nonce})
			.done(function (reply) {
				if (!active) return;
				if (!reply || !reply.success) {
					netwatchError = reply && reply.data && reply.data.message || 'Netwatch status unavailable';
					if (info) info.textContent = netwatchError;
					return;
				}
				netwatch = new Map();
				(reply.data.items || []).forEach(function (item) {
					if (Number.isInteger(Number(item.number))) netwatch.set(Number(item.number), item);
				});
				netwatchLoaded = true;
				window.dispatchEvent(new CustomEvent('afc:vendo-offline-change'));
				netwatchError = '';
				if (info) info.textContent = '';
				renderResults(panel.querySelector('#afc-vendo-search').value);
			})
			.fail(function (xhr) {
				if (!active) return;
				netwatchError = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Cannot read Netwatch status.';
				if (info) info.textContent = netwatchError;
				renderResults(panel.querySelector('#afc-vendo-search').value);
			});
	}

	window.addEventListener('afc:vendo-show-live', function () { if (active) readTotals(); });

	function readTotals() {
		const panel = document.getElementById( 'afc-vendo-panel' );
		if ( ! panel || ! active || (panel.dataset.afcRangeMode && panel.dataset.afcRangeMode !== 'live') ) return;
		const info = panel.querySelector( '[data-vendo-totals-info]' );
		info.textContent = 'Reading total sales…';
		apiRequest( { totals: 1 } ).done( function ( result ) {
			if ( ! active || panel.dataset.afcRangeMode === 'history' ) return;
			if ( ! result || ! result.success ) {
				info.textContent = result && result.data && result.data.message || 'Could not read totals.';
				return;
			}
			const data = result.data || {};
			panel.querySelector( '[data-vendo-total-daily]' ).textContent = formatMoney( data.daily && data.daily.amount );
			panel.querySelector( '[data-vendo-total-monthly]' ).textContent = formatMoney( data.monthly && data.monthly.amount );
			info.textContent = [ statusText( data.daily ), statusText( data.monthly ) ].filter( Boolean ).join( ' · ' );
		} ).fail( function ( xhr ) {
			if ( ! active || panel.dataset.afcRangeMode === 'history' ) return;
			info.textContent = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Cannot reach Vendo core. Check your saved connection.';
		} );
	}

	function salesCard( title, data ) {
		const card = document.createElement( 'div' );
		card.className = 'afc-vendo-sale-card';
		const label = document.createElement( 'span' );
		label.textContent = title;
		const amount = document.createElement( 'strong' );
		amount.textContent = formatMoney( data && data.amount );
		const note = document.createElement( 'small' );
		note.textContent = statusText( data ) || 'Live counter · resets on the router schedule';
		card.append( label, amount, note );
		return card;
	}

	function readVendo( number ) {
		const panel = document.getElementById( 'afc-vendo-panel' );
		if ( ! panel || ! active || ! Number.isInteger( number ) || number < 0 || number > 999 ) return;
		const id = ++requestId;
		current = number;
		const target = panel.querySelector( '[data-vendo-reading]' );
		target.replaceChildren();
		const loading = document.createElement( 'p' );
		loading.className = 'afc-vendo-loading';
		loading.textContent = 'Reading sales for Vendo #' + number + '…';
		target.appendChild( loading );
		apiRequest( { number: number } ).done( function ( result ) {
			if ( id !== requestId || ! active ) return;
			target.replaceChildren();
			if ( ! result || ! result.success ) {
				target.textContent = result && result.data && result.data.message || 'Could not read sales.';
				return;
			}
			const data = result.data || {};
			const owner = findOwner( number );
			const heading = document.createElement( 'div' );
			heading.className = 'afc-vendo-selected-header';
			const name = document.createElement( 'h3' );
			name.textContent = 'Vendo #' + number + ' · ' + ( owner && owner.owner && owner.owner !== '---' ? owner.owner : 'Unknown owner' );
			const detail = document.createElement( 'p' );
			const state = netwatch.get(Number(number));
			detail.textContent = ( owner && owner.location ? owner.location + ' · ' : '' ) + 'MikroTik script #' + data.script_number + (state ? ' · ' + (state.status === 'up' ? 'Online' : state.status === 'down' ? 'Offline' : 'Unknown') + (state.since ? ' since ' + state.since : '') : ' · Netwatch status unavailable');
			heading.append( name, detail );
			const grid = document.createElement( 'div' );
			grid.className = 'afc-vendo-sales-grid';
			grid.append( salesCard( 'Daily', data.daily ), salesCard( 'Monthly', data.monthly ) );
			target.append( heading, grid );
			if (window.afcVendoCollections && typeof window.afcVendoCollections.mount === 'function') {
				window.afcVendoCollections.mount(target, number);
			}
			if ( number >= 400 && number <= 499 ) {
				const mapping = document.createElement( 'p' );
				mapping.className = 'afc-vendo-mapping-note';
				mapping.textContent = 'VLAN ' + number + ' uses script #' + data.script_number + '. The 4xx owner name is not verified in the supplied directory.';
				target.appendChild( mapping );
			}
			const stamp = document.createElement( 'p' );
			stamp.className = 'afc-vendo-stamp';
			stamp.textContent = 'Read-only snapshot · ' + ( data.updated_at || '' ) + ' · Values may be cached for up to 20 seconds.';
			target.appendChild( stamp );
		} ).fail( function ( xhr ) {
			if ( id !== requestId || ! active ) return;
			target.textContent = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || 'Sales request failed.';
		} );
	}

	function boot() {
		if ( ensureUI() ) return;
		const observer = new MutationObserver( function () {
			if ( ensureUI() ) observer.disconnect();
		} );
		observer.observe( document.body, { childList: true, subtree: true } );
		window.setTimeout( function () { observer.disconnect(); }, 15000 );
	}

	document.addEventListener( 'afc:admin-mode-change', function ( event ) {
		if ( event.detail && event.detail.mode !== 'basic' && active ) toggleMode( false );
	} );
	$( boot );
}( jQuery ) );
