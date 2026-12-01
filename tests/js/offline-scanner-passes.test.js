/**
 * Offline scanner PWA: "N aus M" passes offline (owner decision 30.11.2026). The device enforces the
 * limit strictly by its own state: other included dates the package lists for the ticket (`pass_used`
 * → `u`) plus the included dates this device admitted the ticket at (session and scan log). Over-use
 * across devices that were not synced is caught by the server at sync (conflict pass_limit_reached).
 */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
function element() {
	return new Proxy(function () {}, {
		get: (target, prop) => (prop === 'classList' ? { add() {}, remove() {}, toggle() {} } : prop === 'style' || prop === 'dataset' ? {} : element()),
		set: () => true,
		apply: () => element(),
	});
}
function recordingElement() {
	const values = {};
	return new Proxy(function () {}, {
		get: (target, prop) => (prop in values ? values[prop] : prop === 'classList' ? { add() {}, remove() {}, toggle() {} } : prop === 'style' || prop === 'dataset' ? {} : element()),
		set: (target, prop, value) => { values[prop] = value; return true; },
		apply: () => element(),
	});
}
function fakeIndexedDB() {
	const stores = new Map();
	const later = (fn) => setImmediate(fn);
	function storeApi(name) {
		const meta = stores.get(name);
		const keyOf = (v, k) => (undefined !== k ? k : v[meta.keyPath]);
		return {
			get: (k) => ({ result: meta.data.has(k) ? structuredClone(meta.data.get(k)) : undefined }),
			put: (v, k) => { meta.data.set(keyOf(v, k), structuredClone(v)); return {}; },
			getAll: () => ({ result: Array.from(meta.data.values()).map((v) => structuredClone(v)) }),
			delete: (k) => { meta.data.delete(k); return {}; },
			clear: () => { meta.data.clear(); return {}; },
			createIndex() {},
			index: (field) => ({ getAll: (v) => ({ result: Array.from(meta.data.values()).filter((e) => e[field] === v).map((e) => structuredClone(e)) }) }),
		};
	}
	const db = {
		createObjectStore: (name, opts) => { stores.set(name, { keyPath: opts && opts.keyPath, data: new Map() }); return storeApi(name); },
		transaction: (name) => { const tx = { objectStore: () => storeApi(name) }; later(() => tx.oncomplete && tx.oncomplete()); return tx; },
	};
	return {
		stores,
		open: () => { const r = {}; later(() => { r.result = db; if (!stores.size && r.onupgradeneeded) { r.onupgradeneeded(); } r.onsuccess(); }); return r; },
	};
}
const settle = async () => { for (let i = 0; i < 30; i++) { await new Promise((r) => setImmediate(r)); } };
const sha = (code) => require('node:crypto').createHash('sha256').update(code).digest('hex');

async function makeApp() {
	const byId = new Map();
	const idb = fakeIndexedDB();
	const window = {
		document: { getElementById: (id) => { if (!byId.has(id)) byId.set(id, recordingElement()); return byId.get(id); }, querySelector: () => element(), querySelectorAll: () => [], createElement: () => element(), addEventListener() {}, documentElement: {}, title: '' },
		navigator: { onLine: true },
		location: { search: '', pathname: '/', origin: 'https://example.test', href: 'https://example.test/', hash: '' },
		crypto: require('node:crypto').webcrypto,
		TextEncoder, TextDecoder, URL, URLSearchParams, Date, Map, Set, JSON, Promise, Uint8Array, Array, String, Math, Error, Object, RegExp, isNaN,
		atob: (s) => Buffer.from(s, 'base64').toString('binary'),
		setInterval() {}, setTimeout() {}, clearTimeout() {}, console,
		indexedDB: idb, addEventListener() {}, history: { replaceState() {} }, localStorage: { getItem: () => null, setItem() {} },
	};
	window.window = window;
	window.self = window;
	window.globalThis = window;
	const ctx = vm.createContext(window);
	vm.runInContext(fs.readFileSync(path.join(root, 'assets/vendor/tweetnacl/nacl-fast.min.js'), 'utf8'), ctx);
	vm.runInContext(fs.readFileSync(path.join(root, 'assets/offline-scanner/i18n.js'), 'utf8'), ctx);
	vm.runInContext(fs.readFileSync(path.join(root, 'assets/offline-scanner/app.js'), 'utf8'), ctx);
	await settle();
	const app = window.wpcapOffline;
	window.fetch = () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ token: 'tok', device_id: 'dev-1' }) });
	await app.pair('ABCD-EFGH-JKLM-NPQR');
	delete window.fetch;
	app.state.deviceId = 'dev-1';
	app.state.selected = 7;
	const el = (id) => window.document.getElementById(id);
	return { w: window, app, idb, el, log: () => Array.from(idb.stores.get('log').data.values()), kv: () => idb.stores.get('kv').data };
}

/** Package entry as loadPackage() keeps it (verified meta, index by hash). */
function entry(tickets, extra = {}, occurrenceId = 7) {
	const meta = Object.assign({
		expires_at: new Date(Date.now() + 3600e3).toISOString(),
		ticket_types: [{ id: 1, name: 'Standard', multi: false, own_policy: false, areas: [] }, { id: 2, name: 'Wiedereinlass', multi: true, policy: 'reentry', max_entries: 0, own_policy: true, areas: [] }, { id: 3, name: 'Einmalig', multi: false, own_policy: true, areas: [] }],
		occurrence: { id: occurrenceId }, areas: [{ id: 5, name: 'Nord' }, { id: 6, name: 'Süd' }], device_area_id: 0,
		permissions: { undo: true, check_out: true },
		checkout: { staff_area_ids: [], reentry_after_checkout: false, max_reentries: 0 },
	}, extra);
	return { record: { occurrence_id: occurrenceId }, index: new Map(tickets.map((t) => [t.h, t])), meta, error: '' };
}


const PASS = { id: 4, name: 'Festivalpass', areas: [], policy: 'pass', multi: false, pass: true, max_occurrences: 2, occurrence_ids: [7, 8, 9] };
const passEntry = (tickets, occ) => entry(tickets, { ticket_types: [PASS, { id: 1, name: 'Standard', multi: false, own_policy: false, areas: [] }] }, occ);

test('pass_used of a package is attached to its tickets as u (other included dates with an entry)', async () => {
	const { app } = await makeApp();
	const payload = { tickets: [{ h: 'a'.repeat(64), s: 'valid', t: 4 }, { h: 'b'.repeat(32), s: 'valid', t: 4 }], pass_used: { ['a'.repeat(32)]: [8, 'x', 9] } };
	app.attachPassUsed(payload);
	assert.deepStrictEqual(Array.from(payload.tickets[0].u), [8, 9]);
	assert.strictEqual(payload.tickets[1].u, undefined, 'tickets without used dates get none');
	const older = { tickets: [{ h: 'c'.repeat(64), s: 'valid', t: 4 }] };
	app.attachPassUsed(older);
	assert.strictEqual(older.tickets[0].u, undefined, 'packages without pass_used (older server) change nothing');
});

test('N of M: the server-known dates of the package count; at N the scan is refused', async () => {
	const { app } = await makeApp();
	const code = 'd'.repeat(64);
	const one = passEntry([{ h: sha(code), s: 'valid', t: 4, u: [8] }], 7);
	assert.strictEqual(app.decideOffline(one, sha(code)).ok, true, '1 of 2 used elsewhere: admitted');
	const two = passEntry([{ h: sha(code), s: 'valid', t: 4, u: [8, 9] }], 7);
	const d = app.decideOffline(two, sha(code));
	assert.strictEqual(d.ok, false);
	assert.strictEqual(d.result, 'pass_limit_reached');
	const plain = entry([{ h: sha(code), s: 'valid', t: 1 }]);
	assert.strictEqual(app.decideOffline(plain, sha(code)).ok, true, 'other ticket types are not affected');
	const unlimited = passEntry([{ h: sha(code), s: 'valid', t: 4, u: [8, 9] }], 7);
	unlimited.meta.ticket_types[0] = Object.assign({}, PASS, { max_occurrences: undefined, occurrence_ids: undefined });
	assert.strictEqual(app.decideOffline(unlimited, sha(code)).ok, true, 'all-dates passes have no N-of-M check');
});

test('N of M: admissions recorded on this device at other included dates count (session and scan log)', async () => {
	const { app } = await makeApp();
	const code = 'e'.repeat(64);
	const key = sha(code).slice(0, 32);
	const here = passEntry([{ h: sha(code), s: 'valid', t: 4 }], 7);
	app.state.admitted[8] = new Set([key]);
	assert.strictEqual(app.decideOffline(here, sha(code)).ok, true, 'one other date on this device: still admitted');
	app.state.deviceIns = { 9: new Set([key]) };
	assert.strictEqual(app.decideOffline(here, sha(code)).result, 'pass_limit_reached', 'the scan log of another date counts too');
	app.state.admitted = {};
	app.state.deviceIns = { 9: new Set([key]), 12: new Set([key]) };
	assert.strictEqual(app.decideOffline(here, sha(code)).ok, true, 'dates that are not included do not count');
	app.state.deviceIns = { 8: new Set([key]) };
	const both = passEntry([{ h: sha(code), s: 'valid', t: 4, u: [8] }], 7);
	assert.strictEqual(app.decideOffline(both, sha(code)).ok, true, 'a date known to the server and to the device counts once');
});

test('N of M offline end to end: two dates on this device, the third is refused with a readable text', async () => {
	const { w, app, el } = await makeApp();
	const code = 'f'.repeat(64);
	const ticket = () => [{ h: sha(code), s: 'valid', t: 4 }];
	app.state.packages[7] = passEntry(ticket(), 7);
	app.state.packages[8] = passEntry(ticket(), 8);
	app.state.packages[9] = passEntry(ticket(), 9);
	w.navigator.onLine = false;
	app.state.selected = 8;
	await app.handleScan(code);
	await settle();
	assert.strictEqual(el('result-title').textContent, 'Einlass OK (offline)');
	app.state.selected = 9;
	app.lastScan().at = 0;
	await app.handleScan(code);
	await settle();
	assert.strictEqual(el('result-title').textContent, 'Einlass OK (offline)');
	// Restart of the app: the session memory is gone, the scan log still knows both admissions.
	app.state.admitted = {};
	app.state.local = {};
	await app.renderLog();
	app.state.selected = 7;
	app.lastScan().at = 0;
	await app.handleScan(code);
	await settle();
	assert.strictEqual(el('result-title').textContent, 'Pass: alle wählbaren Termine genutzt');
});
