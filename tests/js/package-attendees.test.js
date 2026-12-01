'use strict';
/**
 * Packages (Sales\Packages, follow-up item 3/8): attendee blocks per component ticket of a package in the
 * own checkout (data-kind="package" + data-components in templates/event-card.php) and at the box office
 * (BoxOffice\Page::render_package_rows(): tr[data-kind="package"][data-components]).
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, flush, mockFetch, Event } = require('./lib/load');

const COMPONENTS = [
	{ type: 21, name: 'Samstag', quantity: 1, fields: [{ key: 'size', label: 'Größe', type: 'text', required: 1, scope: 'order' }], name_required: false, attendee_name: 'optional' },
	{ type: 22, name: 'Sonntag', quantity: 2, fields: [], name_required: true, attendee_name: 'required' },
];

function checkout(fetch) {
	return load('assets/checkout.js', {
		window: { WPCAP_CHECKOUT: { url: 'https://example.test/wp-json/wp-pass-captain/v1/checkout', money: { decimal: ',', thousands: '.', symbols: { EUR: '€' } }, i18n: { attendee: 'Teilnehmer:in %d', packageTicket: '%1$s (Paket „%2$s“)', estimate: 'Summe: %s' } } },
		fetch,
		setup(doc, h) {
			doc.body.appendChild(h('form.wpcap-checkout-form', { 'data-heading-level': '3' }, [
				h('label', { for: 'q1' }, 'Standard'), h('input.wpcap-qty#q1', { type: 'number', min: '0', max: '4', value: '0', 'data-type': '11', 'data-price': '2500', 'data-currency': 'EUR', 'data-name': 'Standard', 'data-fields': '[]' }),
				h('label', { for: 'q9' }, 'Wochenende'), h('input.wpcap-qty#q9', { type: 'number', min: '0', max: '4', value: '0', 'data-type': '30', 'data-price': '5000', 'data-currency': 'EUR', 'data-name': 'Wochenende', 'data-fields': '[]', 'data-attendee-name': 'off', 'data-kind': 'package', 'data-components': JSON.stringify(COMPONENTS) }),
				h('div.wpcap-field', [h('label', { for: 'em' }, 'E-Mail *'), h('input#em', { type: 'email', name: 'email', required: true })]),
				h('div.wpcap-attendees'),
				h('p.wpcap-message', { role: 'status' }),
				h('button', { type: 'submit' }, 'Kaufen'),
			]));
		},
	});
}
function setQty(env, id, n) {
	const input = env.document.getElementById(id);
	input.value = String(n);
	input.dispatchEvent(new Event('input', { bubbles: true }));
}

test('checkout: a package gets one attendee block per component ticket, sent with the component type', async () => {
	const fetch = mockFetch(() => ({ status: 201, json: { status: 'complete' } }));
	const env = checkout(fetch);
	const form = env.document.querySelector('form');
	setQty(env, 'q9', 2);
	const sets = form.querySelectorAll('.wpcap-attendee');
	assert.equal(sets.length, 6, '2 packages × (1 Samstag + 2 Sonntag)');
	assert.deepEqual(Array.prototype.map.call(sets, (fs) => fs.dataset.type), ['21', '22', '22', '21', '22', '22']);
	assert.match(sets[0].querySelector('legend').textContent, /Samstag \(Paket „Wochenende“\)/);
	// Order-level field only in the first block of its type; required name from the component setting.
	assert.equal(form.querySelectorAll('.wpcap-attendee [data-key="size"]').length, 1);
	assert.equal(sets[1].querySelector('[data-key="__name"]').required, true);
	assert.equal(sets[0].querySelector('[data-key="__name"]').required, false);
	sets[0].querySelector('[data-key="size"]').value = 'M';
	sets[1].querySelector('[data-key="__name"]').value = 'Kim';
	setQty(env, 'q9', 1);
	assert.equal(form.querySelectorAll('.wpcap-attendee').length, 3);
	assert.equal(form.querySelectorAll('.wpcap-attendee')[1].querySelector('[data-key="__name"]').value, 'Kim', 'entries survive a quantity change');
	form.querySelectorAll('.wpcap-attendee')[2].querySelector('[data-key="__name"]').value = 'Lou';
	env.document.getElementById('em').value = 'b@example.com';
	form.dispatchEvent(new Event('submit', { bubbles: true }));
	await flush();
	const body = fetch.calls[0] && fetch.calls[0].body;
	assert.ok(body, 'checkout request sent');
	assert.deepEqual(body.items.map((i) => [i.ticket_type_id, i.quantity]), [[30, 1]]);
	assert.deepEqual(body.attendees.map((a) => a.ticket_type_id), [21, 22, 22]);
	assert.equal(body.attendees[0].answers.size, 'M');
	assert.equal(body.attendees[1].name, 'Kim');
});

test('checkout: a package without data-components (old template override) renders no attendee blocks', () => {
	const env = checkout();
	env.document.getElementById('q9').removeAttribute('data-components');
	setQty(env, 'q9', 1);
	assert.equal(env.document.querySelectorAll('.wpcap-attendee').length, 0);
});

function pos() {
	return load('assets/boxoffice/pos.js', {
		window: { wpcapPos: { changeLabel: 'Rückgeld:', availabilityUrl: '/avail', heading: 'Teilnehmer', attendee: 'Ticket %1$d · %2$s', packageTicket: '%1$s (Paket „%2$s“)' } },
		setup(doc, h) {
			const cells = (name) => [h('td', name), h('td.wpcap-pos-avail', '∞'), h('td', [h('input.wpcap-pos-qty', { type: 'number', min: '0', value: '0' })])];
			doc.body.appendChild(h('form#wpcap-pos-form', [
				h('table', [h('tbody', [h('tr', { 'data-type': '21', 'data-price': '2500', 'data-name': 'Samstag', 'data-fields': '[]' }, cells('Samstag'))])]),
				h('table', [h('tbody', [h('tr', { 'data-type': '30', 'data-kind': 'package', 'data-price': '5000', 'data-name': 'Wochenende', 'data-fields': '[]', 'data-components': JSON.stringify(COMPONENTS) }, cells('Wochenende'))])]),
				h('label', [h('input', { type: 'radio', name: 'method', value: 'cash' }), 'Bar']),
				h('input', { type: 'text', name: 'tendered' }),
				h('strong#wpcap-pos-total'), h('span#wpcap-pos-change'), h('div#wpcap-pos-attendees'),
				h('button', { type: 'submit' }, 'Verkaufen'),
			]));
			doc.querySelector('input[value="cash"]').checked = true;
		},
	});
}

test('box office: a package row renders blocks per component ticket posted as attendees[component][n]; total uses the package price', () => {
	const env = pos();
	const inputs = env.document.querySelectorAll('.wpcap-pos-qty');
	inputs[1].value = '2';
	inputs[1].dispatchEvent(new Event('input', { bubbles: true }));
	const sets = env.document.querySelectorAll('.wpcap-pos-attendee');
	assert.equal(sets.length, 6);
	assert.ok(sets[0].querySelector('[name="attendees[21][0][answers][size]"]'), 'component field under its own type');
	assert.ok(sets[1].querySelector('[name="attendees[22][0][name]"]'));
	assert.ok(sets[2].querySelector('[name="attendees[22][1][name]"]'));
	assert.ok(sets[3].querySelector('[name="attendees[21][1][name]"]'), 'second package continues the index of the component type');
	assert.ok(sets[5].querySelector('[name="attendees[22][3][name]"]'));
	assert.match(sets[0].querySelector('legend').textContent, /Ticket 1 · Samstag \(Paket „Wochenende“\)/);
	assert.equal(env.document.getElementById('wpcap-pos-total').textContent, '100,00');
});
