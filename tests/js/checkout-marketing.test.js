/**
 * Marketing opt-in at purchase (MarketingConsent::checkout_html() in templates/event-card.php): the checkout
 * sends marketing_optin (checked state) and marketing_optin_version only when the card offers the checkbox;
 * the box is optional, so an unticked box never blocks the order.
 */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { loadCheckout, flush, FakeEvent } = require('./checkout-harness.js');

function card(h, { optin = false } = {}) {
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
	].concat(optin ? [h('div', { class: 'wpcap-field wpcap-marketing-optin' }, [
		h('input', { type: 'hidden', name: 'marketing_optin_version', value: 'a'.repeat(64) }),
		h('input', { id: 'wpcap-8-marketing', type: 'checkbox', name: 'marketing_optin', value: '1' }),
		h('label', { for: 'wpcap-8-marketing' }, ['Ja, ich möchte per E-Mail informiert werden.']),
	])] : []).concat([
		h('button', { type: 'submit', class: 'wpcap-submit' }, ['Bestellen']),
		h('p', { class: 'wpcap-message' }),
	]));
	return h('article', { class: 'wpcap-event' }, [form]);
}

async function order(env, form, tick) {
	const input = form.querySelector('.wpcap-qty[data-type="5"]');
	input.value = '1';
	input.dispatchEvent(new FakeEvent('input', { bubbles: true }));
	const box = form.querySelector('input[name="marketing_optin"]');
	if (box && tick) box.checked = true;
	form.querySelector('[name="email"]').value = 'buyer@example.com';
	form.dispatchEvent(new FakeEvent('submit', { bubbles: true }));
	await flush();
	return env.requests.find((r) => r.body && Array.isArray(r.body.items));
}

test('Marketing opt-in: without the checkbox the payload carries no marketing fields', async () => {
	const env = loadCheckout({ markup: (h) => [card(h)] });
	await flush();
	const sent = await order(env, env.forms[0], false);
	assert.ok(sent, 'order sent');
	assert.ok(!('marketing_optin' in sent.body) && !('marketing_optin_version' in sent.body));
});

test('Marketing opt-in: an unticked box is optional and sends false', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, { optin: true })] });
	await flush();
	const form = env.forms[0];
	assert.strictEqual(form.querySelector('input[name="marketing_optin"]').checked, false, 'never pre-ticked');
	const sent = await order(env, form, false);
	assert.ok(sent, 'order sent although the box is not ticked');
	assert.strictEqual(sent.body.marketing_optin, false);
	assert.strictEqual(sent.body.marketing_optin_version, 'a'.repeat(64));
});

test('Marketing opt-in: a ticked box sends true with the text version shown', async () => {
	const env = loadCheckout({ markup: (h) => [card(h, { optin: true })] });
	await flush();
	const sent = await order(env, env.forms[0], true);
	assert.ok(sent, 'order sent');
	assert.strictEqual(sent.body.marketing_optin, true);
	assert.strictEqual(sent.body.marketing_optin_version, 'a'.repeat(64));
});
