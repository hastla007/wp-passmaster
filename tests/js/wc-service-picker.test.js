'use strict';
/*
 * FE17-W1: time slot picker for WooCommerce block product pages (assets/woocommerce/service-picker.js).
 * Pure helpers (add-item body, validation, week navigation, error mapping), week loading over the
 * Pass Captain REST route, and the block add-to-cart: caught in the capture phase and sent to the
 * Store API with wpcap_service; a picker inside a classic form leaves the form submit alone.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, flush, mockFetch, Event } = require('./lib/load');

const I18N = {
	prevWeek: '← Vorherige Woche', nextWeek: 'Nächste Woche →', weekRange: 'Woche vom %1$s bis %2$s',
	loading: 'Zeitfenster werden geladen …', loadFailed: 'Die Zeitfenster konnten nicht geladen werden. Bitte versuche es erneut.',
	noSlotsWeek: 'In dieser Woche sind keine Zeitfenster frei. Wähle eine andere Woche.', noSlots: 'Für dieses Angebot sind derzeit keine Zeitfenster frei.',
	weekAnnounce: '%1$s: %2$d freie Zeitfenster.', freeOne: '1 Platz frei', freeMany: '%d Plätze frei', slotLabel: '%1$s–%2$s · %3$s',
	selectSlot: 'Bitte wähle ein Zeitfenster.', errEmail: 'Bitte gib eine gültige E-Mail-Adresse ein, z. B. name@example.com.',
	errQuantity: 'Bitte wähle zwischen 1 und %d Plätzen.', adding: 'Zeitfenster wird reserviert …',
	added: 'Das Zeitfenster liegt für 15 Minuten in deinem Warenkorb.', viewCart: 'Warenkorb ansehen',
	failed: 'Das Zeitfenster konnte nicht in den Warenkorb gelegt werden. Bitte versuche es erneut.',
};
const CFG = { product: 501, event: 7, resource: 3, week: '2026-12-07', todayWeek: '2026-11-30', lastWeek: '2026-12-21', tz: 'Europe/Vienna', locale: 'de-DE', maxQty: 4 };
const GLOBAL = { restUrl: 'https://shop.test/wp-json/pass-captain/v1/', storeUrl: 'https://shop.test/wp-json/wc/store/v1/', nonce: 'n1', cartUrl: 'https://shop.test/warenkorb/', i18n: I18N };

/** Server markup of the picker (ServiceSlotPicker::html()). */
function picker(h, cfg) {
	return h('fieldset#wpcap-wc-service.wpcap-wc-service', { 'data-wpcap-wcsp': JSON.stringify(cfg || CFG) }, [
		h('legend', 'Zeitfenster wählen'),
		h('p.wpcap-wc-service-week', [h('a.wpcap-wc-service-prev', { href: '?wpcap_week=2026-11-30' }, '← Vorherige Woche'), h('strong.wpcap-wc-service-label', 'Woche vom 07.12.2026 bis 13.12.2026'), h('a.wpcap-wc-service-next', { href: '?wpcap_week=2026-12-14' }, 'Nächste Woche →')]),
		h('div#wpcap-wc-service-list.wpcap-wc-service-list', [h('ul.wpcap-wc-service-slots', [
			h('li', [h('label', [h('input#s11', { type: 'radio', name: 'wpcap_service_slot', value: '11', 'data-available': '3', required: true }), ' Mo. 10:00'])]),
			h('li', [h('label', [h('input#s12', { type: 'radio', name: 'wpcap_service_slot', value: '12', 'data-available': '1', required: true }), ' Mo. 11:00'])]),
		])]),
		h('p', [h('label', { for: 'wpcap-service-email' }, 'E-Mail-Adresse für die Buchung'), h('input#wpcap-service-email', { type: 'email', name: 'wpcap_service_email', value: '' })]),
		h('input', { type: 'hidden', name: 'wpcap_service_form', value: 'token-1' }),
		h('p.wpcap-wc-service-error', { role: 'alert', hidden: true }),
		h('p.wpcap-wc-service-live', { role: 'status', 'aria-live': 'polite' }),
	]);
}
/** Block add-to-cart (Add to Cart with Options in Interactivity API mode) behind the injected picker. */
function blockPage(responder, extra) {
	const fetch = mockFetch(responder);
	const env = load('assets/woocommerce/service-picker.js', {
		window: Object.assign({ WPCAP_WC_SERVICE: Object.assign({}, GLOBAL) }, extra || {}),
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('div.wpcap-wc-block-service', [
				picker(h),
				h('form#blockform.wc-block-add-to-cart-with-options', { 'data-wp-on--submit': 'actions.addToCart' }, [
					h('input.qty', { type: 'number', name: 'quantity', value: '2' }),
					h('button#add.wc-block-components-product-button__button', { type: 'submit' }, 'In den Warenkorb'),
				]),
			]));
		},
	});
	return Object.assign(env, { fetch });
}

test('pure helpers: add-item body, validation, navigation, error text', () => {
	const env = load('assets/woocommerce/service-picker.js', { window: { WPCAP_WC_SERVICE: { i18n: I18N } } });
	const p = env.window.wpcapWcServicePicker;
	assert.deepEqual(p.addItemBody('501', '2', '11', ' a@b.at ', 'tok'), { id: 501, quantity: 2, wpcap_service: { slot_id: 11, email: 'a@b.at', form: 'tok' } });
	assert.deepEqual(p.validate({ slotId: 11, email: 'a@b.at', quantity: 2 }, 4), []);
	assert.deepEqual(p.validate({ slotId: 0, email: 'x', quantity: 9 }, 4).map((e) => e.message), [I18N.selectSlot, I18N.errEmail, 'Bitte wähle zwischen 1 und 4 Plätzen.']);
	assert.deepEqual(p.navState('2026-11-30', '2026-11-30', '2026-12-21'), { prev: false, next: true });
	assert.deepEqual(p.navState('2026-12-21', '2026-11-30', '2026-12-21'), { prev: true, next: false });
	assert.deepEqual(p.navState('2026-12-07', '2026-11-30', ''), { prev: true, next: false });
	assert.equal(p.errorMessage({ code: 'wpcap_slot_full', message: 'Für &quot;Boot&quot; gibt es <b>nicht genügend Plätze</b>.' }), 'Für "Boot" gibt es nicht genügend Plätze.');
	assert.equal(p.errorMessage({}), I18N.failed);
	assert.equal(p.slotGone({ code: 'wpcap_slot_full' }), true);
	assert.equal(p.slotGone({ code: 'wpcap_service_email' }), false);
	assert.equal(p.apiUrl('https://s.test/?rest_route=/pass-captain/v1/', 'events/7/service-slots', { resource: 3, week: '2026-12-07' }), 'https://s.test/?rest_route=/pass-captain/v1/events/7/service-slots&resource=3&week=2026-12-07');
	assert.equal(p.weekLabel('2026-12-07', 'de-DE'), 'Woche vom 07.12.2026 bis 13.12.2026');
	assert.match(p.slotLabel({ starts_at: '2026-12-07 09:00:00', ends_at: '2026-12-07 10:00:00', available: 1 }, 'de-DE', 'Europe/Vienna'), /10:00–11:00 · 1 Platz frei$/);
	assert.match(p.slotLabel({ starts_at: '2026-12-07 09:00:00', ends_at: '2026-12-07 10:00:00', available: 3 }, 'de-DE', 'Europe/Vienna'), /· 3 Plätze frei$/);
});

test('block: submit is caught and add-item carries wpcap_service', async () => {
	const env = blockPage(() => ({ status: 201, json: { items: [{ id: 501 }] }, headers: { Nonce: 'n2' } }));
	env.document.getElementById('s11').checked = true;
	env.document.getElementById('wpcap-service-email').value = 'kundin@example.com';
	const added = [];
	env.document.body.addEventListener('wc-blocks_added_to_cart', () => added.push(1));
	const allowed = env.document.getElementById('blockform').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush();
	assert.equal(allowed, false, 'default submit prevented');
	const call = env.fetch.calls.find((c) => c.url.includes('cart/add-item'));
	assert.ok(call, 'Store API add-item called');
	assert.equal(call.url, 'https://shop.test/wp-json/wc/store/v1/cart/add-item');
	assert.equal(call.init.method, 'POST');
	assert.equal(call.init.headers.Nonce, 'n1');
	assert.deepEqual(call.body, { id: 501, quantity: 2, wpcap_service: { slot_id: 11, email: 'kundin@example.com', form: 'token-1' } });
	env.timers.run();
	const live = env.document.querySelector('.wpcap-wc-service-live');
	assert.match(live.textContent, /15 Minuten in deinem Warenkorb/);
	assert.equal(live.querySelector('a').getAttribute('href'), 'https://shop.test/warenkorb/');
	assert.equal(added.length, 1, 'mini cart is told about the new item');
	assert.notEqual(env.document.querySelector('input[name="wpcap_service_form"]').value, 'token-1', 'a new form token for the next booking');
	assert.equal(env.window.WPCAP_WC_SERVICE.nonce, 'n2', 'fresh Store API nonce kept');
});

test('block: missing slot or e-mail is reported in the alert region without a request', async () => {
	const env = blockPage(() => ({ status: 201, json: {} }));
	env.document.getElementById('blockform').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush();
	const alert = env.document.querySelector('.wpcap-wc-service-error');
	assert.equal(alert.hidden, false);
	assert.equal(alert.textContent, I18N.selectSlot);
	assert.equal(env.document.activeElement, env.document.getElementById('s11'), 'focus on the first slot');
	assert.equal(env.document.getElementById('s11').getAttribute('aria-invalid'), 'true');
	env.document.getElementById('s12').checked = true;
	env.document.getElementById('wpcap-service-email').value = 'kein-mail';
	env.document.getElementById('blockform').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush();
	assert.equal(alert.textContent, I18N.errEmail);
	assert.equal(env.document.getElementById('wpcap-service-email').getAttribute('aria-invalid'), 'true');
	assert.equal(env.document.getElementById('wpcap-service-email').getAttribute('aria-describedby'), alert.id);
	assert.equal(env.fetch.calls.length, 0);
});

test('block: a Store API refusal is shown; a taken slot reloads the week', async () => {
	const env = blockPage((url) => (url.includes('cart/add-item')
		? { status: 409, json: { code: 'wpcap_slot_full', message: 'Für dieses Zeitfenster gibt es nicht genügend Plätze.', data: { status: 409 } } }
		: { status: 200, json: [{ slot_id: 12, starts_at: '2026-12-07 10:00:00', ends_at: '2026-12-07 11:00:00', available: 1 }] }));
	env.document.getElementById('s11').checked = true;
	env.document.getElementById('wpcap-service-email').value = 'kundin@example.com';
	env.document.getElementById('add').dispatchEvent(new Event('click', { bubbles: true, cancelable: true }));
	env.document.getElementById('blockform').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush();
	assert.equal(env.document.querySelector('.wpcap-wc-service-error').textContent, 'Für dieses Zeitfenster gibt es nicht genügend Plätze.');
	assert.equal(env.fetch.calls.filter((c) => c.url.includes('cart/add-item')).length, 1, 'the click on a submit button does not send twice');
	const reload = env.fetch.calls.find((c) => c.url.includes('service-slots'));
	assert.equal(reload.url, 'https://shop.test/wp-json/pass-captain/v1/events/7/service-slots?resource=3&week=2026-12-07');
	assert.deepEqual(env.document.querySelectorAll('input[name="wpcap_service_slot"]').map((i) => i.value), ['12']);
});

test('week navigation: links become buttons, the next week is loaded in place and announced', async () => {
	const env = blockPage(() => ({ status: 200, json: [] }));
	const prev = env.document.querySelector('button.wpcap-wc-service-prev');
	const next = env.document.querySelector('button.wpcap-wc-service-next');
	assert.ok(prev && next, 'navigation buttons');
	assert.equal(env.document.querySelectorAll('.wpcap-wc-service-week a').length, 0, 'server links replaced');
	assert.equal(prev.getAttribute('aria-controls'), 'wpcap-wc-service-list');
	assert.equal(prev.getAttribute('aria-disabled'), 'false');
	next.dispatchEvent(new Event('click', { bubbles: true }));
	await flush();
	assert.equal(env.fetch.calls[0].url, 'https://shop.test/wp-json/pass-captain/v1/events/7/service-slots?resource=3&week=2026-12-14');
	assert.equal(env.document.querySelector('.wpcap-wc-service-label').textContent, 'Woche vom 14.12.2026 bis 20.12.2026');
	assert.equal(env.document.querySelector('.wpcap-wc-service-empty').textContent, I18N.noSlotsWeek);
	env.timers.run();
	assert.equal(env.document.querySelector('.wpcap-wc-service-live').textContent, 'Woche vom 14.12.2026 bis 20.12.2026: 0 freie Zeitfenster.');
	next.dispatchEvent(new Event('click', { bubbles: true }));
	await flush();
	assert.equal(next.getAttribute('aria-disabled'), 'true', 'no week after the last slot');
	next.dispatchEvent(new Event('click', { bubbles: true }));
	await flush();
	assert.equal(env.fetch.calls.length, 2, 'disabled button loads nothing');
});

test('standalone product button (Single Product block): the link click adds to the cart', async () => {
	const fetch = mockFetch(() => ({ status: 201, json: {} }));
	const env = load('assets/woocommerce/service-picker.js', {
		window: { WPCAP_WC_SERVICE: Object.assign({}, GLOBAL) },
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('div.wpcap-wc-block-service', [picker(h), h('div.wp-block-button', [h('a#btn.wp-block-button__link.add_to_cart_button', { href: 'https://shop.test/produkt/boot/' }, [h('span#inner', 'Termin wählen')])])]));
		},
	});
	env.document.getElementById('s12').checked = true;
	env.document.getElementById('wpcap-service-email').value = 'kundin@example.com';
	const allowed = env.document.getElementById('inner').dispatchEvent(new Event('click', { bubbles: true, cancelable: true }));
	await flush();
	assert.equal(allowed, false, 'link not followed');
	assert.deepEqual(fetch.calls[0].body, { id: 501, quantity: 1, wpcap_service: { slot_id: 12, email: 'kundin@example.com', form: 'token-1' } });
});

test('classic form: the picker only navigates, the form posts its fields itself', async () => {
	const fetch = mockFetch(() => ({ status: 201, json: {} }));
	const env = load('assets/woocommerce/service-picker.js', {
		window: { WPCAP_WC_SERVICE: Object.assign({}, GLOBAL) },
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('form#classic.cart', { method: 'post' }, [picker(h), h('input', { type: 'hidden', name: 'add-to-cart', value: '501' }), h('button#go.single_add_to_cart_button', { type: 'submit' }, 'In den Warenkorb')]));
		},
	});
	const allowed = env.document.getElementById('classic').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush();
	assert.equal(allowed, true, 'classic submit not prevented');
	assert.equal(fetch.calls.length, 0);
	assert.ok(env.document.querySelector('button.wpcap-wc-service-next'), 'week navigation still enhanced');
});
