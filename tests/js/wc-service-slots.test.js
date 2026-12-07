/**
 * FE17-W1: logic of the WooCommerce slot picker (assets/woocommerce/service-slots.js) in Node: the
 * Store API add-item body with wpcap_service, the slots route of a week, week navigation bounds,
 * slot labels in the event time zone, client checks, Store API error texts and when the form is
 * posted instead. Both scripts run in one sandbox without a DOM (helpers of service-booking.js).
 */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
function load(withHelpers) {
	const window = {
		WPCAP_SERVICE_BOOKING: { restUrl: 'https://example.test/wp-json/pass-captain/v1/', i18n: {} },
		WPCAP_WC_SERVICE: {
			restUrl: 'https://example.test/wp-json/pass-captain/v1/',
			storeUrl: 'https://example.test/wp-json/wc/store/v1/',
			i18n: { freeOne: '1 Platz frei', freeMany: '%d Plätze frei', timeRange: '%1$s–%2$s', selectSlot: 'Bitte wähle ein Zeitfenster.', errEmail: 'Bitte gib eine gültige E-Mail-Adresse ein.', errQuantity: 'Bitte wähle zwischen 1 und %d Plätzen.' },
		},
	};
	window.window = window;
	const context = vm.createContext(window);
	if (withHelpers) vm.runInContext(fs.readFileSync(path.join(root, 'assets/service-booking.js'), 'utf8'), context);
	vm.runInContext(fs.readFileSync(path.join(root, 'assets/woocommerce/service-slots.js'), 'utf8'), context);
	return window;
}
const w = load(true);
const ws = w.wpcapWcServiceSlots;
const json = (v) => JSON.stringify(v);

test('without the helpers of service-booking.js the script does nothing', () => {
	assert.strictEqual(load(false).wpcapWcServiceSlots, undefined);
});

test('Store API add-item body carries wpcap_service {slot_id, email, form}', () => {
	assert.strictEqual(json(ws.addItemBody('93001', '2', '17', ' kunde@example.com ', 'abc-123')), json({ id: 93001, quantity: 2, wpcap_service: { slot_id: 17, email: 'kunde@example.com', form: 'abc-123' } }));
	assert.strictEqual(ws.addItemBody(5, 'x', 1, '', '').quantity, 1);
});

test('slots route of a week (pretty and plain permalinks)', () => {
	assert.strictEqual(ws.slotsUrl('https://x.test/wp-json/pass-captain/v1/', { eventId: 5, resourceId: 3 }, '2026-11-16'), 'https://x.test/wp-json/pass-captain/v1/events/5/service-slots?resource=3&week=2026-11-16');
	assert.strictEqual(ws.slotsUrl('https://x.test/?rest_route=/pass-captain/v1/', { eventId: 5, resourceId: 3 }, '2026-11-16'), 'https://x.test/?rest_route=/pass-captain/v1/events/5/service-slots&resource=3&week=2026-11-16');
});

test('week navigation: not before the current week, not after the last week with slots', () => {
	assert.strictEqual(json(ws.weekNav('2026-11-16', '2026-11-16', '2026-11-30')), json({ prev: '', next: '2026-11-23' }));
	assert.strictEqual(json(ws.weekNav('2026-11-30', '2026-11-16', '2026-11-30')), json({ prev: '2026-11-23', next: '' }));
	assert.strictEqual(json(ws.weekNav('2026-10-19', '2026-10-12', '2026-12-28')), json({ prev: '2026-10-12', next: '2026-10-26' }), 'DST week: calendar days');
	assert.strictEqual(ws.weekNav('2026-11-16', '2026-11-16', '').next, '');
});

test('slot label in the event time zone with free places', () => {
	const cfg = { tz: 'Europe/Vienna', locale: 'de-DE' };
	const label = ws.slotLabel({ starts_at: '2026-11-16 09:00:00', ends_at: '2026-11-16 10:00:00', available: 2 }, cfg);
	assert.match(label, /16\. November, 10:00–11:00 · 2 Plätze frei$/);
	assert.match(ws.slotLabel({ starts_at: '2026-11-15 23:30:00', ends_at: '2026-11-16 00:30:00', available: 1 }, cfg), /^Montag, 16\. November, 0?0:30–0?1:30 · 1 Platz frei$/);
});

test('client checks: slot, e-mail and places', () => {
	assert.strictEqual(ws.validate(4, 'a@b.de', 2, 3).length, 0);
	assert.strictEqual(json(ws.validate(0, 'nope', 4, 3).map((e) => e.field)), json(['slot', 'email', 'quantity']));
	assert.strictEqual(ws.validate(4, 'a@b.de', 4, 3)[0].message, 'Bitte wähle zwischen 1 und 3 Plätzen.');
	assert.strictEqual(ws.validate(4, 'a@b.de', 1.5, 3)[0].field, 'quantity');
});

test('Store API error texts are shown as plain text', () => {
	assert.strictEqual(ws.errorText({ code: 'wpcap_service_in_cart', message: '&bdquo;Boot&ldquo; liegt bereits in deinem Warenkorb &amp; ist &#8222;reserviert&#8220;.' }), '&bdquo;Boot&ldquo; liegt bereits in deinem Warenkorb & ist „reserviert“.');
	assert.strictEqual(ws.errorText({ message: '<b>Voll</b>' }), 'Voll');
	assert.strictEqual(ws.errorText(null), '');
});

test('the form is posted instead when the Store API gives no usable answer', () => {
	assert.strictEqual(ws.shouldFallback(0, {}), true, 'network error');
	assert.strictEqual(ws.shouldFallback(401, { code: 'woocommerce_rest_invalid_nonce' }), true);
	assert.strictEqual(ws.shouldFallback(403, { code: 'woocommerce_rest_missing_nonce' }), true);
	assert.strictEqual(ws.shouldFallback(502, {}), true);
	assert.strictEqual(ws.shouldFallback(409, { code: 'wpcap_slot_full' }), false, 'business errors are shown');
	assert.strictEqual(ws.shouldFallback(400, { code: 'wpcap_service_email' }), false);
});
