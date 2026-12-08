'use strict';
/*
 * Box office, packages follow-up (08.12.2026): optional seat choice for package components.
 * - the seat picker of the box office (data-partial) accepts a component without any chosen seat (the server
 *   assigns the best free seats), but not a component with only some of its seats;
 * - pos.js shows the pickers only while "selbst wählen" is ticked, collects the seats on submit into the hidden
 *   field `seats` and stops the submit with the picker's message when a choice is incomplete.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, flush, mockFetch, Event } = require('./lib/load');

const T = { free: 'frei', taken: 'belegt', selected: 'ausgewählt', added: '%s ausgewählt', removed: '%s entfernt', noType: 'Keine passende Ticketart', countMismatch: '%1$s: %2$d von %3$d Plätzen gewählt', seatTaken: 'vergeben', help: 'Hilfe', none: '—', ticketType: 'Ticketart', closed: 'Geschlossen' };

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

/** POS sale form: package 50 = 2 × Parkett (11) + 1 × Balkon (21), one staff picker per date. */
function pos() {
	const served = { '/pos-seats/a': plan({ 11: ['parkett'] }), '/pos-seats/b': plan({ 21: ['parkett'] }) };
	const fetch = mockFetch((url) => ({ json: JSON.parse(JSON.stringify(served[url])) }));
	const components = [{ ticket_type_id: 11, name: 'Parkett', quantity: 2 }, { ticket_type_id: 21, name: 'Balkon', quantity: 1 }];
	const picker = load('assets/seating/picker.js', {
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('form#wpcap-pos-form', [
				h('table', [h('tbody', [h('tr', { 'data-type': '50', 'data-price': '8000', 'data-name': 'Kombi', 'data-fields': '[]', 'data-kind': 'package' }, [
					h('td', 'Kombi'), h('td.wpcap-pos-avail', '∞'),
					h('td', [h('input.wpcap-pos-qty.wpcap-qty', { type: 'number', min: '0', value: '1', 'data-type': '50', 'data-kind': 'package', 'data-name': 'Kombi', 'data-components': JSON.stringify(components) })]),
				])])]),
				h('input', { type: 'checkbox', name: 'seat_manual', value: '1' }),
				h('input', { type: 'hidden', name: 'seats', value: '' }),
				h('div#wpcap-pos-seats', { hidden: '' }, [
					h('p#wpcap-pos-seat-error', { role: 'alert' }),
					h('fieldset.wpcap-seating', { 'data-url': '/pos-seats/a', 'data-i18n': JSON.stringify(T), 'data-package-only': '1', 'data-package-types': '[11]', 'data-partial': '1', hidden: '' }, [h('p.wpcap-seating-status', { role: 'status' })]),
					h('fieldset.wpcap-seating', { 'data-url': '/pos-seats/b', 'data-i18n': JSON.stringify(T), 'data-package-only': '1', 'data-package-types': '[21]', 'data-partial': '1', hidden: '' }, [h('p.wpcap-seating-status', { role: 'status' })]),
				]),
				h('label', [h('input', { type: 'radio', name: 'method', value: 'cash' }), 'Bar']),
				h('strong#wpcap-pos-total'), h('span#wpcap-pos-change'), h('div#wpcap-pos-attendees'),
				h('button', { type: 'submit' }, 'Verkauf buchen'),
			]));
			doc.querySelector('input[value="cash"]').checked = true;
		},
	});
	const env = load('assets/boxoffice/pos.js', { document: picker.document, window: { wpcapPos: { changeLabel: 'Rückgeld:', availabilityUrl: '/avail' } } });
	env.form = env.document.querySelector('form');
	env.boxes = env.document.querySelectorAll('.wpcap-seating');
	env.toggle = (on) => { const box = env.document.querySelector('input[name="seat_manual"]'); box.checked = on; box.dispatchEvent(new Event('change', { bubbles: true })); };
	env.submit = () => { const e = new Event('submit', { bubbles: true }); env.form.dispatchEvent(e); return e; };
	return env;
}

test('box office seats: off by default – no seat field, the pickers stay hidden, the sale is submitted', async () => {
	const env = pos();
	await flush();
	assert.equal(env.document.getElementById('wpcap-pos-seats').hidden, true);
	const e = env.submit();
	assert.equal(e.defaultPrevented, false);
	assert.equal(env.document.querySelector('input[name="seats"]').value, '');
});

test('box office seats: ticked, a component without chosen seats is fine (assigned automatically), chosen seats are sent', async () => {
	const env = pos();
	await flush();
	env.toggle(true);
	assert.equal(env.document.getElementById('wpcap-pos-seats').hidden, false);
	const a = env.boxes[0].querySelectorAll('g.wpcap-seat');
	a[1].click();
	a[2].click();
	const e = env.submit();
	assert.equal(e.defaultPrevented, false, 'Balkon without a choice: best free seat on the server');
	assert.deepEqual(JSON.parse(env.document.querySelector('input[name="seats"]').value), { 11: [2, 3] });
});

test('box office seats: only some seats of a component stop the submit with the picker message', async () => {
	const env = pos();
	await flush();
	env.toggle(true);
	env.boxes[0].querySelectorAll('g.wpcap-seat')[0].click();
	const e = env.submit();
	assert.equal(e.defaultPrevented, true);
	assert.match(env.document.getElementById('wpcap-pos-seat-error').textContent, /Parkett: 1 von 2/);
	env.boxes[0].querySelectorAll('g.wpcap-seat')[3].click();
	env.boxes[1].querySelectorAll('g.wpcap-seat')[0].click();
	const again = env.submit();
	assert.equal(again.defaultPrevented, false, 'a refused submit can be repeated');
	assert.deepEqual(JSON.parse(env.document.querySelector('input[name="seats"]').value), { 11: [1, 4], 21: [1] });
	assert.equal(env.document.getElementById('wpcap-pos-seat-error').textContent, '');
});
