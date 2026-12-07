'use strict';
/**
 * Box office (assets/boxoffice/pos.js): package lines and add-on products (data-kind on the row, BoxOffice\Page)
 * get no participant block, since they have no ticket of their own.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, Event } = require('./lib/load');

function pos() {
	return load('assets/boxoffice/pos.js', {
		window: { wpcapPos: { changeLabel: 'Rückgeld:', availabilityUrl: '/avail', heading: 'Teilnehmer', attendee: 'Ticket %1$d · %2$s' } },
		setup(doc, h) {
			const row = (type, price, name, kind) => h('tr', { 'data-type': type, 'data-price': price, 'data-name': name, 'data-fields': '[]', 'data-kind': kind }, [
				h('td', name), h('td.wpcap-pos-avail', '∞'), h('td', [h('input.wpcap-pos-qty', { type: 'number', min: '0', value: '0' })]),
			]);
			doc.body.appendChild(h('form#wpcap-pos-form', [
				h('table', [h('tbody', [row('1', '2500', 'Standard', 'ticket'), row('2', '5000', 'Wochenende (Paket)', 'package'), row('3', '800', 'Parkplatz (Zusatzprodukt)', 'addon')])]),
				h('label', [h('input', { type: 'radio', name: 'method', value: 'cash', 'data-default-checked': '' }), 'Bar']),
				h('input', { type: 'text', name: 'tendered' }),
				h('strong#wpcap-pos-total'), h('span#wpcap-pos-change'), h('div#wpcap-pos-attendees'),
				h('button', { type: 'submit' }, 'Verkaufen'),
			]));
			doc.querySelector('input[value="cash"]').checked = true;
		},
	});
}
function qty(env, i, n) {
	const input = env.document.querySelectorAll('.wpcap-pos-qty')[i];
	input.value = String(n);
	input.dispatchEvent(new Event('input', { bubbles: true }));
}

test('f5 box office: participant blocks only for ticket rows, not for packages or add-on products', () => {
	const env = pos();
	qty(env, 0, 1);
	qty(env, 1, 2);
	qty(env, 2, 1);
	const sets = env.document.querySelectorAll('.wpcap-pos-attendee');
	assert.equal(sets.length, 1);
	assert.ok(sets[0].querySelector('[name="attendees[1][0][name]"]'));
	assert.equal(env.document.querySelector('#wpcap-pos-total').textContent, '133,00', 'packages and add-ons still count towards the total');
});
