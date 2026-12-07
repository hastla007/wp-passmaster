/**
 * SET-PC-17: additional consents of the checkout (CheckoutConsents::checkout_html() in templates/event-card.php).
 * The checkout sends checkout_consents (ticked boxes: key => text version shown) only when the card has such
 * boxes; boxes are never pre-ticked; a required box that is not ticked stops the order in the browser (the
 * server checks it again).
 */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { loadCheckout, flush, FakeEvent } = require('./checkout-harness.js');

const V1 = 'a'.repeat(64);
const V2 = 'b'.repeat(64);

function box(h, key, version, required) {
	const attrs = { id: 'wpcap-8-consent-' + key, type: 'checkbox', name: 'checkout_consent_' + key, value: '1', 'data-consent-key': key, 'data-consent-version': version };
	if (required) attrs.required = true;
	return h('div', { class: 'wpcap-field wpcap-checkout-consent', 'data-consent': key }, [
		h('input', attrs),
		h('label', { for: 'wpcap-8-consent-' + key }, ['Einwilligung ' + key]),
	]);
}

function card(h, consents) {
	const form = h('form', { class: 'wpcap-checkout-form', id: 'wpcap-8', 'data-occurrence': '8', 'data-heading-level': '3' }, [
		h('fieldset', { class: 'wpcap-types' }, [h('div', { class: 'wpcap-type wpcap-field' }, [
			h('label', { for: 'wpcap-8-5' }, ['Standard']),
			h('input', { id: 'wpcap-8-5', class: 'wpcap-qty', type: 'number', min: '0', max: '10', value: '0', 'data-type': '5', 'data-price': '2500', 'data-currency': 'EUR', 'data-name': 'Standard', 'data-fields': '[]' }),
		])]),
		h('p', { class: 'wpcap-qty-live' }),
		h('p', { class: 'wpcap-estimate' }),
		h('div', { class: 'wpcap-field' }, [h('label', { for: 'wpcap-8-email' }, ['E-Mail *']), h('input', { id: 'wpcap-8-email', name: 'email', type: 'email', required: true })]),
		h('div', { class: 'wpcap-attendees' }),
		h('input', { type: 'hidden', name: 'provider', value: 'manual' }),
	].concat((consents || []).map((c) => box(h, c.key, c.version, c.required))).concat([
		h('button', { type: 'submit', class: 'wpcap-submit' }, ['Bestellen']),
		h('p', { class: 'wpcap-message' }),
	]));
	return h('article', { class: 'wpcap-event' }, [form]);
}

async function order(env, form, tick) {
	const input = form.querySelector('.wpcap-qty[data-type="5"]');
	input.value = '1';
	input.dispatchEvent(new FakeEvent('input', { bubbles: true }));
	(tick || []).forEach((key) => { form.querySelector('input[name="checkout_consent_' + key + '"]').checked = true; });
	form.querySelector('[name="email"]').value = 'buyer@example.com';
	form.dispatchEvent(new FakeEvent('submit', { bubbles: true }));
	await flush();
	return env.requests.find((r) => r.body && Array.isArray(r.body.items));
}

test('Checkout consents: a card without boxes sends no checkout_consents', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, [])] });
	await flush();
	const sent = await order(env, env.forms[0], []);
	assert.ok(sent, 'order sent');
	assert.ok(!('checkout_consents' in sent.body));
});

test('Checkout consents: boxes are never pre-ticked; unticked optional boxes send an empty object', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, [{ key: 'photo', version: V1, required: false }])] });
	await flush();
	const form = env.forms[0];
	assert.strictEqual(form.querySelector('input[name="checkout_consent_photo"]').checked, false, 'never pre-ticked');
	const sent = await order(env, form, []);
	assert.ok(sent, 'order sent although the optional box is not ticked');
	assert.deepStrictEqual(sent.body.checkout_consents, {});
});

test('Checkout consents: ticked boxes send key => text version shown', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, [{ key: 'photo', version: V1, required: false }, { key: 'rules', version: V2, required: true }])] });
	await flush();
	const sent = await order(env, env.forms[0], ['photo', 'rules']);
	assert.ok(sent, 'order sent');
	assert.deepStrictEqual(sent.body.checkout_consents, { photo: V1, rules: V2 });
});

test('Checkout consents: a required box that is not ticked stops the order in the browser', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, [{ key: 'rules', version: V2, required: true }])] });
	await flush();
	const sent = await order(env, env.forms[0], []);
	assert.ok(!sent, 'no order request without the required consent');
});
