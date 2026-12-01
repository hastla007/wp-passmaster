/*
 * Time slot picker of WooCommerce slot products (FE17-W1), progressive enhancement of the
 * server-rendered picker (Integrations\WooCommerce\ServiceSlotPicker, fieldset[data-wpcap-wcsp]).
 *
 * - Every picker: other weeks are loaded without a page reload
 *   (GET …/pass-captain/v1/events/{id}/service-slots?resource=&week=), like assets/service-booking.js.
 * - Picker inside a regular add-to-cart form (classic template, "Add to Cart with Options" with the
 *   compatibility layer): the form posts as before, nothing else changes.
 * - Picker in front of a block add-to-cart (.wpcap-wc-block-service): the block's submit or button
 *   click is caught in the capture phase (before the Interactivity API handlers) and the product is
 *   added with POST …/wc/store/v1/cart/add-item including wpcap_service {slot_id, email, form}.
 *   The server validates the slot exactly like the classic form (hold of 15 minutes).
 *
 * Pure helpers for Store API frontends: window.wpcapWcServicePicker (addItemBody, validate, …).
 * Strings come from the localized catalogue WPCAP_WC_SERVICE.i18n (text domain pass-captain).
 * No inline handlers, no dependencies (wp.data and jQuery are used only when the page has them).
 */
(function () {
	'use strict';
	const config = (typeof window !== 'undefined' && window.WPCAP_WC_SERVICE) || {};
	const t = config.i18n || {};

	/* ---------------------------------------------------------------- Pure helpers (tested in tests/js) */

	function fill(text, values) {
		let i = 0;
		return String(text || '').replace(/%(\d\$)?[sd]/g, function (match, pos) {
			const index = pos ? parseInt(pos, 10) - 1 : i++;
			return values[index] !== undefined ? String(values[index]) : match;
		});
	}
	function addDays(ymd, days) {
		const d = new Date(ymd + 'T00:00:00Z');
		d.setUTCDate(d.getUTCDate() + days);
		return d.toISOString().slice(0, 10);
	}
	function parseUtc(value) {
		return new Date(String(value).replace(' ', 'T') + 'Z');
	}
	function apiUrl(base, path, params) {
		let url = String(base || '') + String(path || '').replace(/^\//, '');
		const query = Object.keys(params || {}).filter(function (k) { return params[k] !== undefined && params[k] !== null && params[k] !== ''; })
			.map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
		if (query) url += (url.indexOf('?') === -1 ? '?' : '&') + query;
		return url;
	}
	/** Week navigation: previous allowed after the current week, next up to the week of the last slot. */
	function navState(week, todayWeek, lastWeek) {
		return { prev: !!week && week > todayWeek, next: !!week && !!lastWeek && week < lastWeek };
	}
	function isEmail(value) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim());
	}
	/** Client check before the request: [{field: 'slot'|'email'|'quantity', message}] (empty = valid). */
	function validate(values, maxQty) {
		const errors = [];
		if (!(Number(values.slotId) > 0)) errors.push({ field: 'slot', message: t.selectSlot || 'Please choose a time slot.' });
		if (!isEmail(values.email)) errors.push({ field: 'email', message: t.errEmail || 'Please enter a valid e-mail address.' });
		const max = Math.max(1, Number(maxQty) || 20);
		const qty = Number(values.quantity);
		if (!Number.isInteger(qty) || qty < 1 || qty > max) errors.push({ field: 'quantity', message: fill(t.errQuantity || '1–%d', [max]) });
		return errors;
	}
	/** Body of POST /wc/store/v1/cart/add-item for a slot product. */
	function addItemBody(productId, quantity, slotId, email, form) {
		return {
			id: Number(productId) || 0,
			quantity: Math.max(1, parseInt(quantity, 10) || 1),
			wpcap_service: { slot_id: Number(slotId) || 0, email: String(email || '').trim(), form: String(form || '') },
		};
	}
	/** Message of a Store API error response ({code, message}), HTML entities and tags removed. */
	function errorMessage(data) {
		const raw = data && typeof data.message === 'string' ? data.message : '';
		const text = raw.replace(/<[^>]*>/g, '').replace(/&quot;/g, '"').replace(/&#0?39;|&apos;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').trim();
		return text || t.failed || 'Error';
	}
	/** Whether the error means the slot list is stale (slot taken or gone). */
	function slotGone(data) {
		return /^wpcap_(slot_full|slot_unavailable|slot_resource_busy|slot_provider_busy|service_slot_invalid|booking_past|booking_too_early)$/.test(String((data && data.code) || ''));
	}
	function formatDate(ymd, locale) {
		return new Intl.DateTimeFormat(locale || undefined, { timeZone: 'UTC', day: '2-digit', month: '2-digit', year: 'numeric' }).format(new Date(ymd + 'T12:00:00Z'));
	}
	function weekLabel(week, locale) {
		return fill(t.weekRange || '%1$s – %2$s', [formatDate(week, locale), formatDate(addDays(week, 6), locale)]);
	}
	/** Radio label like the server: "Mo., 16. Nov. 2026, 10:00–11:00 · 3 Plätze frei". */
	function slotLabel(slot, locale, tz) {
		const start = new Intl.DateTimeFormat(locale || undefined, { timeZone: tz || 'UTC', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(parseUtc(slot.starts_at));
		const end = new Intl.DateTimeFormat(locale || undefined, { timeZone: tz || 'UTC', hour: '2-digit', minute: '2-digit' }).format(parseUtc(slot.ends_at));
		const n = Number(slot.available) || 0;
		const free = n === 1 && t.freeOne ? t.freeOne : fill(t.freeMany || '%d', [n]);
		return fill(t.slotLabel || '%1$s–%2$s · %3$s', [start, end, free]);
	}

	const api = { fill: fill, addDays: addDays, apiUrl: apiUrl, navState: navState, isEmail: isEmail, validate: validate, addItemBody: addItemBody, errorMessage: errorMessage, slotGone: slotGone, weekLabel: weekLabel, slotLabel: slotLabel };
	if (typeof window !== 'undefined') window.wpcapWcServicePicker = api;
	if (typeof module !== 'undefined' && module && module.exports) module.exports = api;
	if (typeof document === 'undefined' || !document.querySelectorAll) return;

	/* ---------------------------------------------------------------- DOM */

	function el(tag, attrs, text) {
		const node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
		if (text) node.textContent = text;
		return node;
	}
	function uuid() {
		return (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
	}
	function announce(live, text) {
		if (!live) return;
		live.textContent = '';
		window.setTimeout(function () { live.textContent = text; }, 40);
	}
	/** The add-to-cart controls of a block: form submit buttons and Woo product buttons. */
	const BUTTONS = 'button[type="submit"], .single_add_to_cart_button, .add_to_cart_button, .wc-block-components-product-button__button';

	function init(fieldset) {
		if (fieldset.dataset.wpcapWcspReady) return;
		let cfg;
		try { cfg = JSON.parse(fieldset.getAttribute('data-wpcap-wcsp') || '{}'); } catch (e) { return; }
		fieldset.dataset.wpcapWcspReady = '1';
		const q = function (sel) { return fieldset.querySelector(sel); };
		const nav = q('.wpcap-wc-service-week');
		const label = q('.wpcap-wc-service-label');
		const list = q('.wpcap-wc-service-list');
		const email = q('input[name="wpcap_service_email"]');
		const formToken = q('input[name="wpcap_service_form"]');
		const errorBox = q('.wpcap-wc-service-error');
		const live = q('.wpcap-wc-service-live');
		const wrapper = fieldset.closest('.wpcap-wc-block-service');
		const state = { week: cfg.week, seq: 0, busy: false };

		/* Week navigation: the server links become buttons that load the week in place. */
		let prev = null;
		let next = null;
		if (nav && label && list) {
			nav.querySelectorAll('a').forEach(function (a) { a.remove(); });
			nav.textContent = '';
			prev = el('button', { type: 'button', class: 'wpcap-wc-service-prev', 'aria-controls': list.id || '' }, t.prevWeek || '←');
			next = el('button', { type: 'button', class: 'wpcap-wc-service-next', 'aria-controls': list.id || '' }, t.nextWeek || '→');
			nav.appendChild(prev);
			nav.appendChild(document.createTextNode(' '));
			nav.appendChild(label);
			nav.appendChild(document.createTextNode(' '));
			nav.appendChild(next);
			prev.addEventListener('click', function () { if (prev.getAttribute('aria-disabled') !== 'true') loadWeek(addDays(state.week, -7)); });
			next.addEventListener('click', function () { if (next.getAttribute('aria-disabled') !== 'true') loadWeek(addDays(state.week, 7)); });
			syncNav();
		}
		function syncNav() {
			const s = navState(state.week, cfg.todayWeek, cfg.lastWeek);
			if (prev) prev.setAttribute('aria-disabled', s.prev ? 'false' : 'true');
			if (next) next.setAttribute('aria-disabled', s.next ? 'false' : 'true');
		}
		function renderSlots(slots) {
			list.textContent = '';
			if (!slots.length) {
				list.appendChild(el('p', { class: 'wpcap-wc-service-empty' }, navState(state.week, cfg.todayWeek, cfg.lastWeek).next ? (t.noSlotsWeek || '') : (t.noSlots || '')));
				return;
			}
			const ul = el('ul', { class: 'wpcap-wc-service-slots' });
			slots.forEach(function (slot) {
				const li = el('li');
				const lab = el('label');
				const input = el('input', { type: 'radio', name: 'wpcap_service_slot', value: String(slot.slot_id), 'data-available': String(slot.available), required: '' });
				lab.appendChild(input);
				lab.appendChild(document.createTextNode(' ' + slotLabel(slot, cfg.locale, cfg.tz)));
				li.appendChild(lab);
				ul.appendChild(li);
			});
			list.appendChild(ul);
		}
		async function loadWeek(week, quiet) {
			const seq = ++state.seq;
			list.setAttribute('aria-busy', 'true');
			if (!quiet) announce(live, t.loading || '');
			let slots = null;
			try {
				const response = await fetch(apiUrl(config.restUrl, 'events/' + cfg.event + '/service-slots', { resource: cfg.resource, week: week }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
				const data = await response.json();
				if (response.ok && Array.isArray(data)) slots = data;
			} catch (e) { slots = null; }
			if (seq !== state.seq) return;
			list.removeAttribute('aria-busy');
			if (!slots) { showError(t.loadFailed || ''); return; }
			state.week = week;
			label.textContent = weekLabel(week, cfg.locale);
			renderSlots(slots);
			syncNav();
			if (!quiet) announce(live, fill(t.weekAnnounce || '%1$s: %2$d', [weekLabel(week, cfg.locale), slots.length]));
		}

		/* Errors: one visible message in the alert region, the field marked as invalid. */
		function clearError() {
			if (errorBox) { errorBox.textContent = ''; errorBox.hidden = true; }
			fieldset.querySelectorAll('[aria-invalid="true"]').forEach(function (input) { input.removeAttribute('aria-invalid'); input.removeAttribute('aria-describedby'); });
		}
		function showError(message, input) {
			if (!errorBox) return;
			if (!errorBox.id) errorBox.id = (fieldset.id || 'wpcap-wc-service') + '-error';
			errorBox.textContent = message;
			errorBox.hidden = false;
			if (input) {
				input.setAttribute('aria-invalid', 'true');
				input.setAttribute('aria-describedby', errorBox.id);
				input.focus();
			}
		}

		if (!wrapper) return; // Classic form: it posts the fields itself.

		/* Block add-to-cart through the Store API. */
		function quantityInput() {
			const scope = wrapper.querySelector('form') || wrapper;
			return scope.querySelector('input.qty, input[name="quantity"]');
		}
		function values() {
			const chosen = fieldset.querySelector('input[name="wpcap_service_slot"]:checked');
			const qty = quantityInput();
			return { slotId: chosen ? Number(chosen.value) : 0, email: email ? email.value : '', quantity: qty ? Number(qty.value) : 1, form: formToken ? formToken.value : '' };
		}
		function cartUpdated(cart, button) {
			try {
				if (window.wp && window.wp.data && typeof window.wp.data.dispatch === 'function') {
					const store = window.wp.data.dispatch('wc/store/cart');
					if (store && typeof store.receiveCart === 'function') store.receiveCart(cart);
				}
			} catch (e) { /* no cart store on this page */ }
			document.body.dispatchEvent(new CustomEvent('wc-blocks_added_to_cart', { bubbles: true, cancelable: true, detail: { preserveCartData: true } }));
			if (window.jQuery) window.jQuery(document.body).trigger('wc_fragment_refresh').trigger('added_to_cart', [{}, '', window.jQuery(button || document.body)]);
		}
		async function addToCart(button) {
			if (state.busy) return;
			clearError();
			const v = values();
			const errors = validate(v, cfg.maxQty);
			if (errors.length) {
				const first = errors[0];
				const input = first.field === 'slot' ? fieldset.querySelector('input[name="wpcap_service_slot"]') : (first.field === 'email' ? email : quantityInput());
				showError(first.message, input);
				return;
			}
			state.busy = true;
			if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
			announce(live, t.adding || '');
			let result = { ok: false, data: {} };
			try {
				const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
				if (config.nonce) headers.Nonce = config.nonce;
				const response = await fetch(apiUrl(config.storeUrl, 'cart/add-item'), { method: 'POST', headers: headers, credentials: 'same-origin', body: JSON.stringify(addItemBody(cfg.product, v.quantity, v.slotId, v.email, v.form)) });
				const fresh = response.headers && typeof response.headers.get === 'function' ? response.headers.get('Nonce') : null;
				if (fresh) config.nonce = fresh;
				let data = {};
				try { data = await response.json(); } catch (e) { data = {}; }
				result = { ok: response.ok, data: data || {} };
			} catch (e) { result = { ok: false, data: {} }; }
			state.busy = false;
			if (button) { button.disabled = false; button.removeAttribute('aria-busy'); }
			if (!result.ok) {
				showError(errorMessage(result.data));
				announce(live, '');
				if (slotGone(result.data)) loadWeek(state.week, true);
				return;
			}
			// A new form token: the next add is a new booking, not the idempotent replay of this one.
			if (formToken) formToken.value = uuid();
			live.textContent = '';
			window.setTimeout(function () {
				live.textContent = (t.added || '') + ' ';
				if (config.cartUrl) live.appendChild(el('a', { href: config.cartUrl }, t.viewCart || ''));
			}, 40);
			cartUpdated(result.data, button);
		}
		function intercept(event, button) {
			event.preventDefault();
			event.stopImmediatePropagation();
			addToCart(button);
		}
		wrapper.addEventListener('submit', function (event) {
			if (!wrapper.contains(event.target)) return;
			intercept(event, event.target.querySelector ? event.target.querySelector(BUTTONS) : null);
		}, true);
		wrapper.addEventListener('click', function (event) {
			const button = event.target && event.target.closest ? event.target.closest(BUTTONS) : null;
			if (!button || !wrapper.contains(button) || fieldset.contains(button)) return;
			// A submit button of a form: the submit event follows and is caught there.
			if (button.form && (button.getAttribute('type') || 'submit') === 'submit' && button.localName === 'button') return;
			intercept(event, button);
		}, true);
	}

	function start() {
		document.querySelectorAll('fieldset[data-wpcap-wcsp]').forEach(init);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
	else start();
})();
