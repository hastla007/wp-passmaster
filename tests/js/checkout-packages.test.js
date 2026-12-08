/**
 * Packages (Sales\Packages, data-kind="package" with data-components in templates/event-card.php): attendee
 * blocks belong to the ticket components of a package (one block per component ticket, sent with the
 * component's ticket_type_id); the package line and add-on products get no attendee block.
 */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { loadCheckout, flush, FakeEvent } = require('./checkout-harness.js');

const components = [
	{ ticket_type_id: 21, name: 'Tagesticket Samstag', quantity: 1, attendee_name: 'required', name_required: true, fields: [{ key: 'diet', label: 'Ernährung', type: 'text', required: 1 }] },
	{ ticket_type_id: 22, name: 'Tagesticket Sonntag', quantity: 2, attendee_name: 'off', name_required: false, fields: [] },
];

function packageCard(h) {
	const qty = (id, price, name, extra) => h('div', { class: 'wpcap-type wpcap-field' }, [
		h('label', { for: 'wpcap-8-' + id }, [name]),
		h('input', Object.assign({ id: 'wpcap-8-' + id, class: 'wpcap-qty', type: 'number', min: '0', max: '10', value: '0', 'data-type': String(id), 'data-price': String(price), 'data-currency': 'EUR', 'data-name': name, 'data-fields': '[]' }, extra || {})),
	]);
	const form = h('form', { class: 'wpcap-checkout-form', id: 'wpcap-8', 'data-occurrence': '8', 'data-heading-level': '3' }, [
		h('fieldset', { class: 'wpcap-types' }, [qty(5, 2500, 'Standard')]),
		h('fieldset', { class: 'wpcap-packages' }, [qty(30, 5000, 'Wochenende', { 'data-kind': 'package', 'data-attendee-name': 'off', 'data-components': JSON.stringify(components) })]),
		h('fieldset', { class: 'wpcap-addons' }, [qty(9, 800, 'Parkplatz', { 'data-kind': 'addon', 'data-attendee-name': 'off' })]),
		h('p', { class: 'wpcap-qty-live' }),
		h('p', { class: 'wpcap-estimate' }),
		h('div', { class: 'wpcap-field' }, [h('label', { for: 'wpcap-8-email' }, ['E-Mail *']), h('input', { id: 'wpcap-8-email', name: 'email', type: 'email', required: true })]),
		h('div', { class: 'wpcap-attendees' }),
		h('input', { type: 'hidden', name: 'provider', value: 'manual' }),
		h('button', { type: 'submit', class: 'wpcap-submit' }, ['Bestellen']),
		h('p', { class: 'wpcap-message' }),
	]);
	return h('article', { class: 'wpcap-event' }, [form]);
}

function setQty(form, type, n) {
	const input = form.querySelector('.wpcap-qty[data-type="' + type + '"]');
	input.value = String(n);
	input.dispatchEvent(new FakeEvent('input', { bubbles: true }));
}

test('f5 packages: one attendee block per component ticket (1 × Saturday + 2 × Sunday per package), none for the package line', async () => {
	const env = loadCheckout({ markup: (h) => [packageCard(h)], i18n: { attendee: 'Teilnehmer:in %d' } });
	await flush();
	const form = env.forms[0];
	setQty(form, 30, 2);
	const blocks = Array.prototype.slice.call(form.querySelectorAll('.wpcap-attendee'));
	assert.deepStrictEqual(blocks.map((b) => b.dataset.type), ['21', '21', '22', '22', '22', '22']);
	assert.ok(blocks[0].querySelector('legend').textContent.indexOf('Tagesticket Samstag · Wochenende') !== -1, 'legend names component and package');
	assert.ok(blocks[0].querySelector('[data-key="__name"]').required, 'required name of the Saturday component');
	assert.ok(blocks[0].querySelector('[data-key="diet"]'), 'participant field of the component');
	assert.strictEqual(blocks[2].querySelector('[data-key="__name"]'), null, 'name off for the Sunday component');
});

test('f5 add-on products get no attendee block', async () => {
	const env = loadCheckout({ markup: (h) => [packageCard(h)] });
	await flush();
	const form = env.forms[0];
	setQty(form, 5, 1);
	setQty(form, 9, 2);
	assert.deepStrictEqual(Array.prototype.map.call(form.querySelectorAll('.wpcap-attendee'), (b) => b.dataset.type), ['5']);
});

test('f5 packages: attendees are sent with the component ticket type, not the package id', async () => {
	const env = loadCheckout({ markup: (h) => [packageCard(h)] });
	await flush();
	const form = env.forms[0];
	setQty(form, 30, 1);
	const first = form.querySelector('.wpcap-attendee');
	first.querySelector('[data-key="__name"]').value = 'Alex Muster';
	first.querySelector('[data-key="diet"]').value = 'vegan';
	form.querySelector('[name="email"]').value = 'buyer@example.com';
	form.dispatchEvent(new FakeEvent('submit', { bubbles: true }));
	await flush();
	const order = env.requests.find((r) => r.body && Array.isArray(r.body.items));
	assert.ok(order, 'checkout request sent');
	assert.deepStrictEqual(order.body.items.map((i) => [i.ticket_type_id, i.quantity]), [[30, 1]]);
	assert.deepStrictEqual(order.body.attendees.map((a) => a.ticket_type_id), [21, 22, 22]);
	assert.strictEqual(order.body.attendees[0].name, 'Alex Muster');
	assert.deepStrictEqual(order.body.attendees[0].answers, { diet: 'vegan' });
	assert.ok(!order.body.attendees.some((a) => a.ticket_type_id === 30), 'no entry for the package line');
});

