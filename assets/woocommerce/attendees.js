/**
 * Pass Captain – participant fields in the WooCommerce checkout block.
 *
 * Renders one fieldset per ticket for ticket types with participant fields (cart extension data
 * `extensions.wpcap.attendee_types`), blocks "Place order" through the checkout validation store
 * while required answers are missing and sends the answers as checkout extension data
 * (`extensions.wpcap.attendees`, JSON). The server validates again.
 * SET-PC-17: additional consents of the events in the cart (`extensions.wpcap.checkout_consents`: key, label,
 * version, required) as never pre-ticked checkboxes; ticked ones are sent as `checkout_consents` (key => text
 * version), a required one that is not ticked blocks "Place order" (and is checked by the server).
 */
(function (wp, wc) {
	'use strict';
	if (!wp || !wp.element || !wp.data || !wc || !wc.blocksCheckout || !wc.blocksCheckout.registerCheckoutBlock) {
		return;
	}
	const h = wp.element.createElement;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const useSelect = wp.data.useSelect;
	const settings = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting('wpcap-woo-attendees_data', {}) : {};
	const t = settings.i18n || {};
	const CART = 'wc/store/cart';
	const CHECKOUT = 'wc/store/checkout';
	const VALIDATION = 'wc/store/validation';
	const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

	function format(template, values) {
		let i = 0;
		return String(template || '').replace(/%(\d+\$)?[sd]/g, function (match, position) {
			const index = position ? parseInt(position, 10) - 1 : i++;
			return values[index] !== undefined ? String(values[index]) : '';
		});
	}

	function slots(types) {
		const list = [];
		let number = 0;
		types.forEach(function (type) {
			for (let i = 0; i < Number(type.quantity || 0); i++) {
				number++;
				list.push({ type: type, index: i, number: number });
			}
		});
		return list;
	}

	function errorsFor(types, values) {
		const errors = {};
		slots(types).forEach(function (slot) {
			const entry = ((values[slot.type.ticket_type_id] || [])[slot.index]) || {};
			const base = 'wpcap-att-' + slot.type.ticket_type_id + '-' + slot.index;
			if (entry.email && !EMAIL.test(entry.email)) {
				errors[base + '-email'] = t.invalidEmail || 'Invalid e-mail address.';
			}
			if (slot.type.name_required && !String(entry.name || '').trim()) {
				errors[base + '-name'] = format(t.required || 'Please fill in "%s".', [t.name || 'Name']);
			}
			(slot.type.fields || []).forEach(function (field) {
				if (field.scope === 'order' && slot.index > 0) return;
				const value = (entry.answers || {})[field.key];
				const empty = field.type === 'checkbox' ? value !== '1' : (Array.isArray(value) ? !value.length : !String(value || '').trim());
				if (field.required && empty) {
					errors[base + '-' + field.key] = format(t.required || 'Please fill in "%s".', [field.label]);
				} else if (field.type === 'email' && !empty && !EMAIL.test(String(value))) {
					errors[base + '-' + field.key] = t.invalidEmail || 'Invalid e-mail address.';
				}
			});
		});
		return errors;
	}

	// SET-PC-17: validation ids and errors of the required consents that are not ticked.
	function consentId(key) { return 'wpcap-consent-' + key; }
	function consentErrors(offers, ticked) {
		const errors = {};
		(offers || []).forEach(function (offer) {
			if (offer.required && !ticked[offer.key]) errors[consentId(offer.key)] = format(t.consentRequired || 'Please confirm: "%s"', [offer.label]);
		});
		return errors;
	}
	function consentPayload(offers, ticked) {
		const out = {};
		(offers || []).forEach(function (offer) { if (ticked[offer.key]) out[offer.key] = String(offer.version || '1'); });
		return out;
	}

	function Field(props) {
		const id = props.id;
		const error = props.error && !props.error.hidden ? props.error.message : '';
		const common = {
			id: id,
			'aria-invalid': error ? 'true' : 'false',
			'aria-describedby': error ? id + '-error' : undefined,
			required: !!props.required,
		};
		let control;
		if (props.type === 'multiselect') {
			// A680: a group of checkboxes; the value is the list of chosen labels.
			const chosen = Array.isArray(props.value) ? props.value : [];
			control = h('fieldset', { id: id, 'aria-describedby': common['aria-describedby'] },
				h('legend', null, props.label + (props.required ? ' *' : '')),
				(props.options || []).map(function (option, n) {
					return h('label', { key: n, htmlFor: id + '-o' + n }, h('input', {
						id: id + '-o' + n,
						type: 'checkbox',
						checked: chosen.indexOf(option) !== -1,
						onChange: function (event) {
							const next = chosen.filter(function (v) { return v !== option; });
							if (event.target.checked) next.push(option);
							props.onChange(next);
						},
					}), ' ' + option);
				}));
		} else if (props.type === 'select') {
			control = [
				h('label', { htmlFor: id, key: 'l' }, props.label + (props.required ? ' *' : '')),
				h('select', Object.assign({ key: 'c' }, common, { value: props.value || '', onChange: function (event) { props.onChange(event.target.value); } }),
					[h('option', { key: '', value: '' }, t.choose || '–')].concat((props.options || []).map(function (option) { return h('option', { key: option, value: option }, option); }))),
			];
		} else if (props.type === 'checkbox') {
			control = h('label', { htmlFor: id }, h('input', Object.assign({}, common, {
				type: 'checkbox',
				checked: props.value === '1',
				onChange: function (event) { props.onChange(event.target.checked ? '1' : ''); },
			})), h('span', null, props.label + (props.required ? ' *' : '')));
		} else {
			const tag = props.type === 'textarea' ? 'textarea' : 'input';
			const attrs = Object.assign({}, common, {
				value: props.value || '',
				onChange: function (event) { props.onChange(event.target.value); },
			});
			if (tag === 'input') {
				attrs.type = ({ email: 'email', tel: 'tel', date: 'date' })[props.type] || 'text';
				attrs.autoComplete = 'off';
				if (props.type === 'number') attrs.inputMode = 'decimal';
			}
			if (props.maxLength) attrs.maxLength = props.maxLength;
			control = [
				h('label', { htmlFor: id, key: 'l' }, props.label + (props.required ? ' *' : (props.optional ? ' ' + props.optional : ''))),
				h(tag, Object.assign({ key: 'c' }, attrs)),
			];
		}
		return h('div', { className: 'wpcap-woo-field wpcap-woo-field--' + (props.type || 'text') },
			control,
			props.description ? h('small', null, props.description) : null,
			error ? h('p', { className: 'wpcap-woo-error', id: id + '-error', role: 'alert' }, error) : null
		);
	}

	function AttendeeFields() {
		const types = useSelect(function (select) {
			const cart = select(CART).getCartData();
			return (cart && cart.extensions && cart.extensions.wpcap && cart.extensions.wpcap.attendee_types) || [];
		}, []);
		// Optional marketing opt-in (PassCaptain\MarketingConsent): { label, version } or null; never pre-ticked.
		const marketing = useSelect(function (select) {
			const cart = select(CART).getCartData();
			return (cart && cart.extensions && cart.extensions.wpcap && cart.extensions.wpcap.marketing_optin) || null;
		}, []);
		const [optin, setOptin] = useState(false);
		// SET-PC-17: additional consents (never pre-ticked).
		const consents = useSelect(function (select) {
			const cart = select(CART).getCartData();
			return (cart && cart.extensions && cart.extensions.wpcap && cart.extensions.wpcap.checkout_consents) || [];
		}, []);
		const [ticked, setTicked] = useState({});
		const [values, setValues] = useState({});
		const ids = slots(types).reduce(function (all, slot) {
			const base = 'wpcap-att-' + slot.type.ticket_type_id + '-' + slot.index;
			all.push(base + '-email');
			if (slot.type.name_required) all.push(base + '-name');
			(slot.type.fields || []).forEach(function (field) { all.push(base + '-' + field.key); });
			return all;
		}, []);
		consents.forEach(function (offer) { if (offer.required) ids.push(consentId(offer.key)); });
		const validation = useSelect(function (select) {
			const store = select(VALIDATION);
			const out = {};
			ids.forEach(function (id) { out[id] = store.getValidationError(id); });
			return out;
		}, [ids.join('|')]);

		useEffect(function () {
			wp.data.dispatch(CHECKOUT).setExtensionData('wpcap', {
				attendees: JSON.stringify(values),
				marketing_optin: !!(marketing && optin),
				marketing_optin_version: marketing ? String(marketing.version || '') : '',
				checkout_consents: consentPayload(consents, ticked),
			});
			const errors = Object.assign(errorsFor(types, values), consentErrors(consents, ticked));
			const store = wp.data.dispatch(VALIDATION);
			const current = wp.data.select(VALIDATION);
			const set = {};
			const clear = [];
			ids.forEach(function (id) {
				if (errors[id]) {
					const existing = current.getValidationError(id);
					set[id] = { message: errors[id], hidden: existing ? existing.hidden : true };
				} else {
					clear.push(id);
				}
			});
			if (Object.keys(set).length) store.setValidationErrors(set);
			if (clear.length) store.clearValidationErrors(clear);
		}, [values, JSON.stringify(types), optin, marketing ? marketing.version : '', JSON.stringify(consents), JSON.stringify(ticked)]);

		useEffect(function () {
			return function () { wp.data.dispatch(VALIDATION).clearValidationErrors(ids); };
		}, [ids.join('|')]);

		const marketingField = marketing ? h('div', { className: 'wpcap-woo-field wpcap-woo-field--checkbox wpcap-woo-marketing' },
			h('label', { htmlFor: 'wpcap-woo-marketing-optin' }, h('input', {
				id: 'wpcap-woo-marketing-optin',
				type: 'checkbox',
				checked: optin,
				onChange: function (event) { setOptin(!!event.target.checked); },
			}), h('span', null, String(marketing.label || '')))) : null;

		const consentFields = consents.length ? h('div', { className: 'wpcap-woo-consents' }, consents.map(function (offer) {
			return h(Field, {
				key: offer.key,
				id: consentId(offer.key),
				type: 'checkbox',
				label: String(offer.label || ''),
				required: !!offer.required,
				value: ticked[offer.key] ? '1' : '',
				error: validation[consentId(offer.key)],
				onChange: function (v) {
					setTicked(function (previous) { return Object.assign({}, previous, { [offer.key]: v === '1' }); });
				},
			});
		})) : null;

		if (!types.length) return consentFields ? h('div', null, consentFields, marketingField) : marketingField;

		function update(typeId, index, key, value) {
			setValues(function (previous) {
				const next = Object.assign({}, previous);
				const list = (next[typeId] || []).slice();
				const entry = Object.assign({ answers: {} }, list[index] || {});
				if (key === '__name') entry.name = value;
				else if (key === '__email') entry.email = value;
				else entry.answers = Object.assign({}, entry.answers, { [key]: value });
				list[index] = entry;
				next[typeId] = list;
				return next;
			});
		}

		return h('div', { className: 'wpcap-woo-attendees', id: 'wpcap-woo-attendees' },
			h('h2', { className: 'wc-block-components-title wc-block-components-checkout-step__title' }, t.title || 'Attendees'),
			slots(types).map(function (slot) {
				const typeId = slot.type.ticket_type_id;
				const entry = ((values[typeId] || [])[slot.index]) || {};
				const base = 'wpcap-att-' + typeId + '-' + slot.index;
				return h('fieldset', { className: 'wpcap-woo-attendee', key: base },
					h('legend', null, format(t.ticket || 'Ticket %1$d · %2$s', [slot.number, slot.type.label])),
					h(Field, { id: base + '-name', label: t.name || 'Name', required: !!slot.type.name_required, optional: slot.type.name_required ? '' : t.optional, value: entry.name, maxLength: 190, error: validation[base + '-name'], onChange: function (v) { update(typeId, slot.index, '__name', v); } }),
					h(Field, { id: base + '-email', type: 'email', label: t.email || 'E-mail', optional: t.optional, value: entry.email, error: validation[base + '-email'], onChange: function (v) { update(typeId, slot.index, '__email', v); } }),
					(slot.type.fields || []).filter(function (field) { return field.scope !== 'order' || slot.index === 0; }).map(function (field) {
						const id = base + '-' + field.key;
						return h(Field, {
							key: id,
							id: id,
							type: field.type,
							label: field.label + (field.scope === 'order' ? ' ' + (t.perOrder || '') : ''),
							required: field.required,
							options: field.options,
							description: [field.help, field.purpose].filter(Boolean).join(' '),
							value: (entry.answers || {})[field.key],
							maxLength: field.type === 'textarea' ? undefined : 2000,
							error: validation[id],
							onChange: function (v) { update(typeId, slot.index, field.key, v); },
						});
					})
				);
			}),
			consentFields,
			marketingField
		);
	}

	wc.blocksCheckout.registerCheckoutBlock({
		metadata: {
			name: 'pass-captain/woo-attendees',
			parent: ['woocommerce/checkout-contact-information-block'],
		},
		component: AttendeeFields,
		force: true,
	});
})(window.wp, window.wc);
