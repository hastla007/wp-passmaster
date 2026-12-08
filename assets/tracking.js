/**
 * Privacy-friendly commerce events for the native checkout (docs/TRACKING.md).
 *
 * Fires `wpcap:track` on document with detail { event, currency, value, items, transaction_id? } for
 * view_item, add_to_cart, remove_from_cart, begin_checkout and purchase – without personal data (no
 * e-mail, names or order ids that open the portal). No tracker is loaded: the site decides (after
 * consent) whether to forward the events, e.g. to its tag manager.
 *
 * Attribution: utm_source / utm_medium / utm_campaign of the landing URL and the referrer host are kept
 * for the browser session (sessionStorage) and sent with the order (payload "attribution"); the server
 * stores them reduced to safe characters and deletes them after the retention period.
 */
(function () {
	'use strict';
	const KEY = 'wpcap_attribution';

	function clean(value) {
		return String(value || '').toLowerCase().replace(/[^a-z0-9_.-]/g, '').slice(0, 64);
	}

	function captureAttribution(win) {
		try {
			const params = new URLSearchParams(win.location.search || '');
			const fresh = {};
			['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (name) {
				const value = clean(params.get(name));
				if (value) fresh[name.slice(4)] = value;
			});
			let ref = '';
			try { ref = win.document.referrer ? new URL(win.document.referrer).hostname : ''; } catch (e) { ref = ''; }
			if (ref && ref !== win.location.hostname) fresh.ref = clean(ref);
			if (Object.keys(fresh).length) win.sessionStorage.setItem(KEY, JSON.stringify(fresh));
			const stored = JSON.parse(win.sessionStorage.getItem(KEY) || 'null');
			return stored && typeof stored === 'object' ? stored : null;
		} catch (e) {
			return null; // Storage blocked: no attribution.
		}
	}

	// ISO 4217 minor units, the same lists as PHP PassCaptain\Money (tests/integration compares them). Used when
	// the checkout configuration (WPCAP_CHECKOUT.money.decimals, filter wpcap_currency_decimals) is missing.
	const ZERO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
	const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

	/** Decimals of the currency's minor unit (0 JPY, 2 EUR, 3 KWD) – never a fixed "/100". */
	function decimals(currency) {
		const code = String(currency || '').toUpperCase();
		let configured;
		try { configured = ((window.WPCAP_CHECKOUT || {}).money || {}).decimals; } catch (e) { configured = null; }
		if (configured && Number.isInteger(configured[code])) return Math.max(0, Math.min(4, configured[code]));
		if (ZERO_DECIMALS.indexOf(code) !== -1) return 0;
		if (THREE_DECIMALS.indexOf(code) !== -1) return 3;
		return 2;
	}

	/** Minor amount (integer) as a decimal number in the major unit, e.g. 2500 EUR → 25, 2500 JPY → 2500. */
	function major(minor, currency) {
		return (Math.round(Number(minor) || 0)) / Math.pow(10, decimals(currency));
	}

	/** Items of a checkout form with quantity > 0 (or all ticket types for view_item). */
	function items(form, all) {
		const out = [];
		form.querySelectorAll('.wpcap-qty').forEach(function (qty) {
			const quantity = Number(qty.value) || 0;
			if (!all && quantity < 1) return;
			out.push({ item_id: String(qty.dataset.type), item_name: qty.dataset.name || '', price: major(qty.dataset.price, qty.dataset.currency), quantity: all ? 1 : quantity, currency: qty.dataset.currency || '' });
		});
		return out;
	}

	function total(list) {
		const places = list.length ? decimals(list[0].currency) : 2;
		return Number(list.reduce(function (sum, item) { return sum + item.price * item.quantity; }, 0).toFixed(places));
	}

	function fire(doc, event, list, extra) {
		const currency = list.length ? list[0].currency : '';
		const detail = Object.assign({ event: event, currency: currency, value: total(list), items: list.map(function (item) { return { item_id: item.item_id, item_name: item.item_name, price: item.price, quantity: item.quantity }; }) }, extra || {});
		doc.dispatchEvent(new CustomEvent('wpcap:track', { detail: detail }));
		return detail;
	}

	/**
	 * Return page after a hosted payment (Stripe, PayPal, Mollie): the payment notice carries the order's
	 * conversion data (data-wpcap-purchase, minor units, short order number only). Fires `purchase` once
	 * per order and browser session, so reloading the return page does not count the sale twice.
	 */
	function returnPurchase(win) {
		const doc = win.document;
		doc.querySelectorAll('[data-wpcap-purchase]').forEach(function (node) {
			let data;
			try { data = JSON.parse(node.getAttribute('data-wpcap-purchase') || ''); } catch (e) { return; }
			if (!data || typeof data !== 'object' || !data.transaction_id) return;
			const seen = 'wpcap_purchase_' + clean(data.transaction_id);
			try {
				if (win.sessionStorage.getItem(seen)) return;
				win.sessionStorage.setItem(seen, '1');
			} catch (e) { /* Storage blocked: fire for this page view. */ }
			const currency = String(data.currency || '');
			const list = (Array.isArray(data.items) ? data.items : []).map(function (item) {
				return { item_id: String(item.item_id), item_name: String(item.item_name || ''), price: major(item.price_minor, currency), quantity: Number(item.quantity) || 0, currency: currency };
			});
			fire(doc, 'purchase', list, { transaction_id: String(data.transaction_id), value: major(data.value_minor, currency), currency: currency });
		});
	}

	function init(win) {
		const doc = win.document;
		const attribution = captureAttribution(win);
		const last = new WeakMap();
		doc.querySelectorAll('.wpcap-checkout-form').forEach(function (form) {
			fire(doc, 'view_item', items(form, true));
			last.set(form, {});
		});
		returnPurchase(win);
		doc.addEventListener('input', function (event) {
			const qty = event.target;
			if (!qty.classList || !qty.classList.contains('wpcap-qty')) return;
			const form = qty.closest('.wpcap-checkout-form');
			if (!form) return;
			const seen = last.get(form) || {};
			const before = seen[qty.dataset.type] || 0;
			const now = Number(qty.value) || 0;
			seen[qty.dataset.type] = now;
			last.set(form, seen);
			if (now === before) return;
			const item = { item_id: String(qty.dataset.type), item_name: qty.dataset.name || '', price: major(qty.dataset.price, qty.dataset.currency), quantity: Math.abs(now - before), currency: qty.dataset.currency || '' };
			fire(doc, now > before ? 'add_to_cart' : 'remove_from_cart', [item]);
		});
		doc.addEventListener('wpcap:checkout-payload', function (event) {
			const detail = event.detail || {};
			if (!detail.form || detail.error) return;
			if (attribution && detail.payload) detail.payload.attribution = attribution;
			fire(doc, 'begin_checkout', items(detail.form, false));
		});
		doc.addEventListener('wpcap:checkout-complete', function (event) {
			const detail = event.detail || {};
			const order = detail.order || {};
			const list = detail.form ? items(detail.form, false) : [];
			const extra = { transaction_id: String(order.reference || '') };
			if (typeof order.total_minor === 'number') extra.value = major(order.total_minor, order.currency || (list.length ? list[0].currency : ''));
			if (order.currency) extra.currency = String(order.currency);
			fire(doc, 'purchase', list, extra);
		});
	}

	if (typeof module === 'object' && module && module.exports) {
		module.exports = { init: init, clean: clean, captureAttribution: captureAttribution, items: items, decimals: decimals, major: major, ZERO_DECIMALS: ZERO_DECIMALS, THREE_DECIMALS: THREE_DECIMALS };
	} else {
		init(window);
	}
})();
