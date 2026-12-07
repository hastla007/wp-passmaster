/*
 * Time-slot picker of WooCommerce slot products (PASS-FE-17, FE17-W1).
 *
 * Enhances the server-rendered picker (ServiceSlots::render_picker(), fieldset[data-wpcap-wc-service]):
 *  - week navigation without a page load: GET …/pass-captain/v1/events/{id}/service-slots?resource=&week=
 *    (the links keep their ?wpcap_week= target, so without JavaScript the page reloads instead);
 *  - on block product pages (config mode "store", form of ServiceSlotPicker::form()) the form is sent
 *    through the Store API: POST …/wc/store/v1/cart/add-item with {id, quantity, wpcap_service:
 *    {slot_id, email, form}}; the mini cart store is refreshed from the response. If the Store API is
 *    not reachable (network, nonce) the form is posted normally. The classic form is never intercepted.
 * Builds on the helpers of assets/service-booking.js (window.wpcapServiceBooking). Strings come from
 * WPCAP_WC_SERVICE.i18n (text domain pass-captain).
 */
(function () {
	'use strict';
	const root = typeof window !== 'undefined' ? window : {};
	const config = root.WPCAP_WC_SERVICE || {};
	const t = config.i18n || {};
	const sb = root.wpcapServiceBooking;
	if (!sb) return;
	const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

	/* ---------------------------------------------------------------- Pure helpers (tested in tests/js) */

	/** Store API cart/add-item body of a slot line. */
	function addItemBody(productId, quantity, slotId, email, form) {
		return { id: Number(productId) || 0, quantity: Math.max(1, parseInt(quantity, 10) || 1), wpcap_service: { slot_id: Number(slotId) || 0, email: String(email || '').trim(), form: String(form || '') } };
	}
	/** Route of the free slots of one week of the resource. */
	function slotsUrl(restUrl, cfg, week) {
		return sb.apiUrl(restUrl, 'events/' + Number(cfg.eventId) + '/service-slots', { resource: cfg.resourceId, week: week });
	}
	/** Neighbour weeks ('' when there is nothing to navigate to): not before today's week, not after the last week with slots. */
	function weekNav(week, todayWeek, lastWeek) {
		const prev = sb.addDays(week, -7);
		const next = sb.addDays(week, 7);
		return { prev: week > todayWeek ? prev : '', next: lastWeek && next <= lastWeek ? next : '' };
	}
	/** "Montag, 16. November, 10:00–11:00 · 2 Plätze frei" (event time zone). */
	function slotLabel(slot, cfg) {
		const day = sb.formatDay(sb.localDate(slot.starts_at, cfg.tz), cfg.locale);
		const time = sb.fill(t.timeRange || '%1$s–%2$s', [sb.formatTime(slot.starts_at, cfg.locale, cfg.tz), sb.formatTime(slot.ends_at, cfg.locale, cfg.tz)]);
		return day + ', ' + time + ' · ' + sb.plural(Number(slot.available), t.freeOne, t.freeMany);
	}
	/** Client-side checks before the request (the server checks again): [{field, message}]. */
	function validate(slotId, email, quantity, max) {
		const errors = [];
		if (!Number(slotId)) errors.push({ field: 'slot', message: t.selectSlot || 'Select a slot.' });
		if (!EMAIL.test(String(email || '').trim())) errors.push({ field: 'email', message: t.errEmail || 'Invalid e-mail address.' });
		const n = Number(quantity);
		const limit = Math.max(1, Number(max) || 20);
		if (!Number.isInteger(n) || n < 1 || n > limit) errors.push({ field: 'quantity', message: sb.fill(t.errQuantity || '1–%d', [limit]) });
		return errors;
	}
	/** Plain text of a Store API error message (escaped HTML from the server). */
	function errorText(data) {
		const raw = data && typeof data.message === 'string' ? data.message : '';
		return raw.replace(/<[^>]*>/g, '').replace(/&(#\d+|#x[0-9a-f]+|quot|amp|lt|gt|apos|#039);/gi, function (m, code) {
			const named = { quot: '"', amp: '&', lt: '<', gt: '>', apos: "'" };
			const key = code.toLowerCase();
			if (named[key]) return named[key];
			const n = key.charAt(1) === 'x' ? parseInt(key.slice(2), 16) : parseInt(key.slice(1), 10);
			return Number.isFinite(n) ? String.fromCharCode(n) : m;
		}).trim();
	}
	/** Whether a failed Store API answer should fall back to posting the form (no usable answer, nonce/session). */
	function shouldFallback(status, data) {
		if (!status) return true;
		const code = data && typeof data.code === 'string' ? data.code : '';
		return status >= 500 || code === 'woocommerce_rest_missing_nonce' || code === 'woocommerce_rest_invalid_nonce' || (!code && status !== 400 && status !== 409);
	}

	const api = { addItemBody: addItemBody, slotsUrl: slotsUrl, weekNav: weekNav, slotLabel: slotLabel, validate: validate, errorText: errorText, shouldFallback: shouldFallback };
	root.wpcapWcServiceSlots = api;
	if (typeof document === 'undefined' || !document.querySelectorAll) return;

	/* ---------------------------------------------------------------- DOM */

	function el(tag, attrs, text) {
		const node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
		if (text) node.textContent = text;
		return node;
	}
	function announce(live, text) {
		if (!live) return;
		live.textContent = '';
		window.setTimeout(function () { live.textContent = text; }, 40);
	}
	function weekHref(week) {
		const url = new URL(window.location.href);
		url.searchParams.set('wpcap_week', week);
		url.hash = 'wpcap-wc-service';
		return url.toString();
	}

	function init(box) {
		let cfg;
		try { cfg = JSON.parse(box.getAttribute('data-wpcap-wc-service') || '{}'); } catch (e) { return; }
		if (box.dataset.wpcapReady) return;
		box.dataset.wpcapReady = '1';
		const nav = box.querySelector('.wpcap-wc-service-week');
		const list = box.querySelector('.wpcap-wc-service-list');
		const live = box.querySelector('.wpcap-wc-service-live');
		const form = box.closest('form');
		let week = cfg.week;
		let seq = 0;

		function renderNav() {
			const n = weekNav(week, cfg.todayWeek, cfg.lastWeek);
			nav.textContent = '';
			if (n.prev) {
				nav.appendChild(el('a', { class: 'wpcap-wc-service-prev', 'data-week': n.prev, href: weekHref(n.prev) }, nav.dataset.prevLabel));
				nav.appendChild(document.createTextNode(' '));
			}
			nav.appendChild(el('strong', {}, sb.fill(t.weekRange || '%1$s – %2$s', [sb.formatDate(week, cfg.locale), sb.formatDate(sb.addDays(week, 6), cfg.locale)])));
			if (n.next) {
				nav.appendChild(document.createTextNode(' '));
				nav.appendChild(el('a', { class: 'wpcap-wc-service-next', 'data-week': n.next, href: weekHref(n.next) }, nav.dataset.nextLabel));
			}
		}
		function renderSlots(slots) {
			list.textContent = '';
			if (!slots.length) {
				list.appendChild(el('p', {}, t.noSlotsWeek || ''));
				return;
			}
			const ul = el('ul', { class: 'wpcap-wc-service-slots', style: 'list-style:none;margin-left:0' });
			slots.forEach(function (slot) {
				const li = el('li');
				const label = el('label');
				const input = el('input', { type: 'radio', name: 'wpcap_service_slot', value: String(slot.slot_id), required: '', 'data-available': String(slot.available) });
				label.appendChild(input);
				label.appendChild(document.createTextNode(' ' + slotLabel(slot, cfg)));
				li.appendChild(label);
				ul.appendChild(li);
			});
			list.appendChild(ul);
		}
		async function load(target, focusSelector) {
			const mine = ++seq;
			list.setAttribute('aria-busy', 'true');
			announce(live, t.loading || '');
			let slots = null;
			try {
				const response = await fetch(slotsUrl(config.restUrl, cfg, target), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
				slots = response.ok ? await response.json() : null;
			} catch (e) { // Network error: reported below.
			}
			if (mine !== seq) return;
			list.removeAttribute('aria-busy');
			if (!Array.isArray(slots)) {
				announce(live, t.loadFailed || '');
				return;
			}
			week = target;
			renderNav();
			renderSlots(slots);
			const label = sb.fill(t.weekRange || '%1$s – %2$s', [sb.formatDate(week, cfg.locale), sb.formatDate(sb.addDays(week, 6), cfg.locale)]);
			announce(live, slots.length ? sb.fill(t.weekAnnounce || '%1$s: %2$d', [label, slots.length]) : sb.fill(t.weekAnnounceNone || '%s', [label]));
			const again = nav.querySelector(focusSelector) || nav.querySelector('a') || list.querySelector('input');
			if (again) again.focus();
		}

		if (nav) {
			nav.dataset.prevLabel = box.getAttribute('data-prev-label') || '←';
			nav.dataset.nextLabel = box.getAttribute('data-next-label') || '→';
			nav.addEventListener('click', function (event) {
				const link = event.target.closest('a[data-week]');
				if (!link || !list) return;
				event.preventDefault();
				load(link.getAttribute('data-week'), link.classList.contains('wpcap-wc-service-prev') ? '.wpcap-wc-service-prev' : '.wpcap-wc-service-next');
			});
		}

		if (cfg.mode !== 'store' || !form || !config.storeUrl) return;
		const status = form.querySelector('.wpcap-wc-service-status');
		const button = form.querySelector('[name="add-to-cart"]');
		const qty = form.querySelector('[name="quantity"]');
		const email = form.querySelector('[name="wpcap_service_email"]');
		const formKey = form.querySelector('[name="wpcap_service_form"]');
		let fallback = false;

		function clearErrors() {
			form.querySelectorAll('.wpcap-field-error').forEach(function (node) { node.remove(); });
			form.querySelectorAll('[aria-invalid="true"]').forEach(function (input) { input.removeAttribute('aria-invalid'); input.removeAttribute('aria-describedby'); });
		}
		function markField(input, message, id) {
			const note = el('p', { id: id, class: 'wpcap-field-error' }, message);
			const anchor = input.type === 'radio' ? list : input;
			anchor.insertAdjacentElement('afterend', note);
			if (input.type !== 'radio') {
				input.setAttribute('aria-invalid', 'true');
				input.setAttribute('aria-describedby', id);
			}
		}

		form.addEventListener('submit', async function (event) {
			if (fallback) return;
			event.preventDefault();
			clearErrors();
			const chosen = form.querySelector('input[name="wpcap_service_slot"]:checked');
			const errors = validate(chosen ? chosen.value : 0, email ? email.value : '', qty ? Number(qty.value) : 1, cfg.maxQty);
			if (errors.length) {
				errors.forEach(function (error, i) {
					const input = error.field === 'slot' ? (list.querySelector('input') || null) : (error.field === 'email' ? email : qty);
					if (input) markField(input, error.message, 'wpcap-wc-service-err-' + cfg.productId + '-' + i);
				});
				status.textContent = errors.map(function (e) { return e.message; }).join(' ');
				const first = errors[0].field === 'slot' ? list.querySelector('input') : (errors[0].field === 'email' ? email : qty);
				if (first) first.focus();
				return;
			}
			button.disabled = true;
			button.setAttribute('aria-busy', 'true');
			status.textContent = t.adding || '…';
			const body = addItemBody(cfg.productId, qty ? qty.value : 1, chosen.value, email.value, formKey ? formKey.value : '');
			let response = null;
			let data = {};
			try {
				response = await fetch(sb.apiUrl(config.storeUrl, 'cart/add-item'), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Nonce: config.nonce || '' }, body: JSON.stringify(body) });
				try { data = await response.json(); } catch (e) { data = {}; }
			} catch (e) { // Network error: falls back to posting the form.
			}
			button.disabled = false;
			button.removeAttribute('aria-busy');
			if (response && response.ok) {
				if (formKey) formKey.value = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now());
				if (window.wp && wp.data && wp.data.dispatch) {
					try { const cart = wp.data.dispatch('wc/store/cart'); if (cart && cart.receiveCart) cart.receiveCart(data); } catch (e) {}
				}
				status.textContent = '';
				status.appendChild(document.createTextNode((t.added || '') + ' '));
				if (config.cartUrl) status.appendChild(el('a', { href: config.cartUrl }, t.viewCart || ''));
				return;
			}
			if (shouldFallback(response ? response.status : 0, data)) {
				// The Store API is not usable here: post the form like the classic one (same server path).
				fallback = true;
				status.textContent = t.adding || '…';
				if (form.requestSubmit) { form.requestSubmit(button); return; }
				form.appendChild(el('input', { type: 'hidden', name: button.name, value: button.value }));
				form.submit();
				return;
			}
			status.textContent = errorText(data) || t.failed || '';
			if (data && data.code === 'wpcap_slot_full') load(week, '.wpcap-wc-service-next');
		});
	}

	document.querySelectorAll('[data-wpcap-wc-service]').forEach(init);
})();
