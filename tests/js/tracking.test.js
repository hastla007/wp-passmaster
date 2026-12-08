'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { load, Event } = require('./lib/load');

function storage() {
	const m = new Map();
	return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k) };
}

function page(url, referrer) {
	const env = load('assets/tracking.js', {
		url: url || 'https://example.test/tickets/',
		window: { sessionStorage: storage() },
		setup(doc, h) {
			doc.referrer = referrer || '';
			doc.body.appendChild(h('form.wpcap-checkout-form', [
				h('input.wpcap-qty#q1', { type: 'number', value: '0', 'data-type': '11', 'data-price': '2500', 'data-currency': 'EUR', 'data-name': 'Standard' }),
				h('input.wpcap-qty#q2', { type: 'number', value: '0', 'data-type': '12', 'data-price': '1000', 'data-currency': 'EUR', 'data-name': 'Ermäßigt' }),
				h('input', { type: 'email', name: 'email', value: 'anna@example.com' }),
			]));
		},
	});
	const events = [];
	env.document.addEventListener('wpcap:track', (e) => events.push(e.detail));
	env.exports.init(env.window);
	return { env, events };
}

test('view_item lists the ticket types without personal data', () => {
	const { events } = page();
	assert.equal(events.length, 1);
	assert.equal(events[0].event, 'view_item');
	assert.deepEqual(events[0].items.map((i) => i.item_id), ['11', '12']);
	assert.equal(events[0].currency, 'EUR');
	assert.ok(!JSON.stringify(events[0]).includes('anna@'), 'no e-mail in events');
});

test('quantity changes fire add_to_cart / remove_from_cart with the difference', () => {
	const { env, events } = page();
	const q = env.document.getElementById('q1');
	q.value = '3'; q.dispatchEvent(new Event('input', { bubbles: true }));
	q.value = '1'; q.dispatchEvent(new Event('input', { bubbles: true }));
	assert.deepEqual(events.slice(1).map((e) => [e.event, e.items[0].quantity, e.value]), [['add_to_cart', 3, 75], ['remove_from_cart', 2, 50]]);
});

test('begin_checkout adds the session attribution to the payload; purchase uses the short reference only', () => {
	const { env, events } = page('https://example.test/tickets/?utm_source=Newsletter&utm_medium=email&utm_campaign=sommer%2F2027&email=x@y.z', 'https://www.partner.example/blog/post?id=1');
	const form = env.document.querySelector('.wpcap-checkout-form');
	const q = env.document.getElementById('q2');
	q.value = '2'; q.dispatchEvent(new Event('input', { bubbles: true }));
	const payload = {};
	env.document.dispatchEvent(new env.window.CustomEvent('wpcap:checkout-payload', { detail: { form, items: [], payload, error: '' } }));
	assert.deepEqual(payload.attribution, { source: 'newsletter', medium: 'email', campaign: 'sommer2027', ref: 'www.partner.example' });
	env.document.dispatchEvent(new env.window.CustomEvent('wpcap:checkout-complete', { detail: { form, order: { reference: '3F2A-9C1E', total_minor: 1800, currency: 'EUR', public_id: 'secret' } } }));
	const begin = events.find((e) => e.event === 'begin_checkout');
	const purchase = events.find((e) => e.event === 'purchase');
	assert.equal(begin.value, 20);
	assert.equal(purchase.transaction_id, '3F2A-9C1E');
	assert.equal(purchase.value, 18);
	assert.ok(!JSON.stringify(purchase).includes('secret'));
});

test('a blocked checkout (payload error) fires no begin_checkout', () => {
	const { env, events } = page();
	const form = env.document.querySelector('.wpcap-checkout-form');
	env.document.dispatchEvent(new env.window.CustomEvent('wpcap:checkout-payload', { detail: { form, payload: {}, error: 'Sitzplatz fehlt' } }));
	assert.equal(events.filter((e) => e.event === 'begin_checkout').length, 0);
});

/** Page with one ticket type in the given currency (price in minor units) and optional checkout config. */
function currencyPage(currency, priceMinor, checkoutConfig) {
	const win = { sessionStorage: storage() };
	if (checkoutConfig) win.WPCAP_CHECKOUT = checkoutConfig;
	const env = load('assets/tracking.js', {
		url: 'https://example.test/tickets/',
		window: win,
		setup(doc, h) {
			doc.body.appendChild(h('form.wpcap-checkout-form', [
				h('input.wpcap-qty#q1', { type: 'number', value: '0', 'data-type': '21', 'data-price': String(priceMinor), 'data-currency': currency, 'data-name': 'Standard' }),
			]));
		},
	});
	const events = [];
	env.document.addEventListener('wpcap:track', (e) => events.push(e.detail));
	env.exports.init(env.window);
	return { env, events };
}

test('TODO L892/L915: values use the minor unit of the currency, never a fixed /100 (JPY 0, KWD 3 decimals)', () => {
	const jpy = currencyPage('JPY', 2500);
	assert.equal(jpy.events[0].items[0].price, 2500, 'JPY has no minor unit: 2500 yen stay 2500');
	const q = jpy.env.document.getElementById('q1');
	q.value = '2'; q.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(jpy.events[1].value, 5000);
	const form = jpy.env.document.querySelector('.wpcap-checkout-form');
	jpy.env.document.dispatchEvent(new jpy.env.window.CustomEvent('wpcap:checkout-complete', { detail: { form, order: { reference: 'AB12-CD34', total_minor: 5000, currency: 'JPY' } } }));
	assert.equal(jpy.events.find((e) => e.event === 'purchase').value, 5000);

	const kwd = currencyPage('KWD', 12345);
	assert.equal(kwd.events[0].items[0].price, 12.345, '12345 fils = 12.345 KWD');
	const k = kwd.env.document.getElementById('q1');
	k.value = '3'; k.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(kwd.events[1].value, 37.035, 'total rounded to three decimals, no float noise');

	const eur = currencyPage('EUR', 1999);
	assert.equal(eur.events[0].items[0].price, 19.99);
});

test('TODO L915: the checkout configuration (wpcap_currency_decimals) wins over the built-in ISO table', () => {
	const { events, env } = currencyPage('XTS', 12345, { money: { decimals: { XTS: 3 } } });
	assert.equal(events[0].items[0].price, 12.345);
	assert.equal(env.exports.decimals('xts'), 3, 'lower-case codes are normalised');
	const fallback = currencyPage('OMR', 1000);
	assert.equal(fallback.env.exports.decimals('OMR'), 3);
	assert.equal(fallback.env.exports.decimals('BHD'), 3);
	assert.equal(fallback.env.exports.decimals('ISK'), 0);
	assert.equal(fallback.env.exports.decimals('CHF'), 2);
});

function returnPage(data, store) {
	const env = load('assets/tracking.js', {
		url: 'https://example.test/konzert/?wpcap_payment=success&order=abc&wpcap_rk=k',
		window: { sessionStorage: store || storage() },
		setup(doc, h) {
			doc.body.appendChild(h('div.wpcap-payment-notice', { 'data-wpcap-purchase': typeof data === 'string' ? data : JSON.stringify(data) }));
		},
	});
	const events = [];
	env.document.addEventListener('wpcap:track', (e) => events.push(e.detail));
	env.exports.init(env.window);
	return events;
}

test('return page after a hosted payment fires purchase once per order and session', () => {
	const data = { transaction_id: '3F2A-9C1E', currency: 'EUR', value_minor: 4550, items: [{ item_id: '11', item_name: 'Standard', price_minor: 2000, quantity: 2 }] };
	const store = storage();
	const first = returnPage(data, store);
	assert.equal(first.length, 1);
	assert.equal(first[0].event, 'purchase');
	assert.equal(first[0].transaction_id, '3F2A-9C1E');
	assert.equal(first[0].value, 45.5, 'order total including fees');
	assert.equal(first[0].currency, 'EUR');
	assert.deepEqual(first[0].items, [{ item_id: '11', item_name: 'Standard', price: 20, quantity: 2 }]);
	assert.equal(returnPage(data, store).length, 0, 'a reload of the return page does not count the sale again');
	assert.equal(returnPage(data).length, 1, 'another browser session counts it');
});

test('return page purchase uses the minor unit of the currency; broken data fires nothing', () => {
	const jpy = returnPage({ transaction_id: 'AB12-CD34', currency: 'JPY', value_minor: 3000, items: [{ item_id: '5', item_name: 'S', price_minor: 1500, quantity: 2 }] });
	assert.equal(jpy[0].value, 3000);
	assert.equal(jpy[0].items[0].price, 1500);
	assert.equal(returnPage('{broken').length, 0);
	assert.equal(returnPage({ currency: 'EUR', value_minor: 1 }).length, 0, 'no transaction id, no event');
});
