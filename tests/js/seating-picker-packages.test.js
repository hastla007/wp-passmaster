'use strict';
/*
 * Packages follow-up 4 (pk4): seats per seated component of a package in the checkout seat picker.
 * - the card's picker counts the tickets of a chosen package's components (data-components) as tickets of
 *   their own types, so the buyer picks one seat per component ticket and the payload `seats` is keyed by
 *   the component's ticket_type_id;
 * - a picker for seated components of another date (data-package-only) is shown only while such a package is
 *   chosen, never locks the card's form when that date is closed, and adds its seats to the same payload.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, flush, mockFetch, Event, CustomEvent } = require('./lib/load');

const T = { free: 'frei', taken: 'belegt', selected: 'ausgewählt', added: '%s ausgewählt', removed: '%s entfernt', noType: 'Keine passende Ticketart', countMismatch: '%1$s: %2$d von %3$d Plätzen gewählt', seatTaken: 'vergeben', help: 'Hilfe', none: '—', ticketType: 'Ticketart', closed: 'Geschlossen' };

/** Seat map of a date: type => zones, four seats in one row. */
function plan(types) {
	return {
		width: 300, height: 200, occurrence_status: 'scheduled', sales_open: true,
		categories: [{ key: 'kat1', name: 'Kategorie 1', color: '#123456' }],
		zones: [{ key: 'parkett', name: 'Parkett' }],
		types,
		areas: [],
		seats: [1, 2, 3, 4].map((n) => ({ id: n, kind: 'seat', label: 'Platz ' + n, row: 'Reihe 1', seat: String(n), zone: 'parkett', category: 'kat1', status: 'free', x: 20 + 30 * n, y: 40 })),
	};
}

/**
 * Card of date A: single ticket 11 (seated on A), package 50 = 2 × type 11 + 1 × type 21 (seated on date B) +
 * an add-on (no entry in data-components). The card's picker serves A, a package-only picker serves B.
 */
function card(opts) {
	opts = opts || {};
	const served = { '/seats/a': plan({ 11: ['parkett'] }), '/seats/b': opts.closedB ? { occurrence_id: 2, occurrence_status: 'ended', sales_open: false, message: 'Termin B vorbei' } : plan({ 21: ['parkett'] }) };
	const fetch = mockFetch((url) => ({ json: JSON.parse(JSON.stringify(served[url])) }));
	const components = [{ ticket_type_id: 11, name: 'Parkett', quantity: 2 }, { ticket_type_id: 21, name: 'Sonntag Parkett', quantity: 1 }];
	const env = load('assets/seating/picker.js', {
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('form.wpcap-checkout-form', [
				h('input.wpcap-qty', { type: 'number', value: String(opts.single ?? 0), 'data-type': '11', 'data-name': 'Parkett' }),
				h('input.wpcap-qty', { type: 'number', value: String(opts.packages ?? 0), 'data-type': '50', 'data-name': 'Kombi', 'data-kind': 'package', 'data-components': JSON.stringify(components) }),
				h('div.wpcap-seating', { 'data-url': '/seats/a', 'data-i18n': JSON.stringify(T) }, [h('p.wpcap-seating-status', { role: 'status' })]),
				h('div.wpcap-seating', { 'data-url': '/seats/b', 'data-i18n': JSON.stringify(T), 'data-package-only': '1', 'data-package-types': '[21]', hidden: '' }, [h('p.wpcap-seating-status', { role: 'status' })]),
			]));
		},
	});
	const boxes = env.document.querySelectorAll('.wpcap-seating');
	env.a = boxes[0];
	env.b = boxes[1];
	env.form = env.document.querySelector('form');
	env.setPackages = (n) => { const input = env.document.querySelectorAll('.wpcap-qty')[1]; input.value = String(n); input.dispatchEvent(new Event('change', { bubbles: true })); };
	return env;
}
function payload(env) {
	const detail = { form: env.form, items: [], payload: {}, error: '', field: null };
	env.document.dispatchEvent(new CustomEvent('wpcap:checkout-payload', { detail }));
	return detail;
}

test('package: the card picker asks for one seat per ticket of the component of its date', async () => {
	const env = card({ packages: 1 });
	await flush();
	// 1 package = 2 × Parkett (type 11) on this date.
	assert.match(payload(env).error, /Parkett: 0 von 2/);
	const seats = env.a.querySelectorAll('g.wpcap-seat');
	seats[0].click();
	seats[1].click();
	const b = env.b.querySelectorAll('g.wpcap-seat');
	b[2].click();
	const d = payload(env);
	assert.equal(d.error, '');
	assert.deepEqual(d.payload.seats, { 11: [1, 2], 21: [3] }, 'both pickers add their seats, keyed by the component types');
});

test('package: the picker of another date is shown only while a package needs it', async () => {
	const env = card({ packages: 0 });
	await flush();
	assert.equal(env.b.hidden, true, 'no package chosen');
	assert.equal(payload(env).error, '', 'nothing to choose');
	env.setPackages(2);
	assert.equal(env.b.hidden, false);
	const d = payload(env);
	assert.match(d.error, /Parkett: 0 von 4|Sonntag Parkett: 0 von 2/);
	env.setPackages(0);
	assert.equal(env.b.hidden, true);
});

test('package: the component name is used when the component is not sold on its own on the card', async () => {
	const env = card({ packages: 1 });
	await flush();
	env.a.querySelectorAll('g.wpcap-seat')[0].click();
	env.a.querySelectorAll('g.wpcap-seat')[1].click();
	assert.match(payload(env).error, /^Sonntag Parkett: 0 von 1/);
});

test('package: a closed date of a component blocks only orders with that package, not the card', async () => {
	const env = card({ closedB: true, single: 1 });
	await flush();
	const qty = env.document.querySelectorAll('.wpcap-qty');
	assert.equal(qty[0].disabled, false, 'the card stays usable');
	assert.equal(env.form.dataset.salesClosed, undefined);
	env.a.querySelectorAll('g.wpcap-seat')[0].click();
	assert.equal(payload(env).error, '', 'single ticket order goes through');
	env.setPackages(1);
	assert.match(payload(env).error, /Parkett: 1 von 3/, 'first refusal stands: seats of date A missing');
	env.a.querySelectorAll('g.wpcap-seat')[1].click();
	env.a.querySelectorAll('g.wpcap-seat')[2].click();
	assert.equal(payload(env).error, 'Termin B vorbei', 'with seats of A chosen, the closed date B refuses the package');
});
