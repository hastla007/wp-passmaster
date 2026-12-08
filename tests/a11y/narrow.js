'use strict';
/*
 * SET-PC-P5-08: the wide settings screens at 320 CSS px (WCAG 1.4.10 Reflow).
 *
 *   WPCAP_A11Y_BASE=http://127.0.0.1:8890 node narrow.js [--fail-on=critical|serious|moderate|minor|none]
 *
 * For each screen (Settings → Invoices and Settings → Tools):
 *  - the page itself does not scroll horizontally (document width); wide tables scroll only inside their region
 *    (elements of the screen content sticking out of the viewport outside a .wpcap-table-scroll region are listed);
 *  - every scroll region is role="region", has a non-empty aria-label and tabindex="0";
 *  - every region is reached with Tab (keyboard walk from the top of the page), shows a visible focus
 *    indicator and scrolls with the arrow keys when its table is wider than the region;
 *  - axe-core (same rule set as run.js) at 320 px: no violation at or above --fail-on (default: serious) and
 *    no violation that the same screen does not already have at 1280 px (nothing new caused by the narrow layout).
 *
 * Exit code 1 when a check fails, 2 on setup errors. Writes report/narrow-<timestamp>.json.
 */
const fs = require('fs');
const path = require('path');
const { BASE, REPORT_DIR, launch, login, axe } = require('./lib');

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')));
const FAIL_ON = args['fail-on'] || 'serious';
const ORDER = ['critical', 'serious', 'moderate', 'minor'];
const WIDTH = 320;
const SCREENS = [
	{ name: 'Settings: Invoices', query: 'page=wpcap-settings&tab=invoices', minRegions: 1 },
	{ name: 'Settings: Tools', query: 'page=wpcap-settings&tab=tools', minRegions: 1 },
];

let failures = 0;
function check(name, ok, detail) {
	console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? ' (' + detail + ')' : ''}`);
	if (!ok) failures++;
}

/** Horizontal overflow of the page and the outermost elements that stick out of the viewport outside a scroll region. */
async function overflow(page) {
	return page.evaluate(() => {
		const de = document.documentElement;
		const vw = de.clientWidth;
		const offenders = [];
		for (const el of document.querySelectorAll('#wpbody-content *')) {
			if (el.closest('.wpcap-table-scroll')) continue;
			const b = el.getBoundingClientRect();
			if (!b.width || !b.height || b.right <= vw + 1) continue;
			const cs = getComputedStyle(el);
			if (cs.visibility === 'hidden' || cs.position === 'fixed') continue;
			const parent = el.parentElement && el.parentElement.getBoundingClientRect();
			if (parent && parent.right > vw + 1 && !el.parentElement.matches('.wpcap-table-scroll')) continue; // only the outermost offender
			offenders.push(el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.classList.length ? '.' + Array.from(el.classList).join('.') : '') + ' (right edge ' + Math.round(b.right) + ' px)');
		}
		return { viewport: vw, scrollWidth: Math.max(de.scrollWidth, document.body.scrollWidth), offenders: offenders.slice(0, 10) };
	});
}

/** The scroll regions of the Pass Captain screen with their attributes and sizes. */
async function regions(page) {
	return page.$$eval('#wpbody-content .wpcap-admin .wpcap-table-scroll', (els) => els.map((el, i) => {
		el.setAttribute('data-narrow-region', String(i));
		return {
			index: i,
			role: el.getAttribute('role'),
			label: (el.getAttribute('aria-label') || '').trim(),
			tabindex: el.getAttribute('tabindex'),
			scrollable: el.scrollWidth > el.clientWidth + 1,
		};
	}));
}

/** Walks the page with Tab from the top; returns the region indexes that received focus (with focus/scroll results). */
async function keyboardWalk(page, total, max = 1500) {
	const reached = new Map();
	await page.evaluate(() => { if (document.activeElement) document.activeElement.blur(); window.scrollTo(0, 0); });
	for (let i = 0; i < max && reached.size < total; i++) {
		await page.keyboard.press('Tab');
		const f = await page.evaluate(() => {
			const el = document.activeElement;
			if (!el || !el.hasAttribute('data-narrow-region')) return null;
			const cs = getComputedStyle(el);
			return {
				index: Number(el.getAttribute('data-narrow-region')),
				focusVisible: (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none'),
				scrollable: el.scrollWidth > el.clientWidth + 1,
			};
		});
		if (!f || reached.has(f.index)) continue;
		if (f.scrollable) {
			const before = await page.evaluate(() => document.activeElement.scrollLeft);
			for (let k = 0; k < 5; k++) await page.keyboard.press('ArrowRight');
			await page.waitForTimeout(150);
			f.scrolled = (await page.evaluate(() => document.activeElement.scrollLeft)) > before;
			await page.evaluate(() => { document.activeElement.scrollLeft = 0; });
		}
		reached.set(f.index, f);
	}
	return reached;
}

const key = (v, n) => v.id + ' @ ' + n.target;

(async () => {
	const { browser, ctx } = await launch();
	await login(ctx);
	const results = [];
	for (const screen of SCREENS) {
		const url = BASE + '/wp-admin/admin.php?' + screen.query;
		console.log(`${screen.name} at ${WIDTH} px – ${url}`);
		const result = { name: screen.name, url };
		results.push(result);

		// Baseline: the same screen at the desktop width of run.js (1280 px).
		const wide = await ctx.newPage();
		const wideResponse = await wide.goto(url, { waitUntil: 'load' });
		const baseline = wideResponse && wideResponse.status() === 200 ? await axe(wide, '#wpbody-content') : { violations: [] };
		await wide.close();
		const known = new Set(baseline.violations.flatMap((v) => v.nodes.map((n) => key(v, n))));

		const page = await ctx.newPage();
		await page.setViewportSize({ width: WIDTH, height: 800 });
		const response = await page.goto(url, { waitUntil: 'load' });
		const status = response ? response.status() : 0;
		check('the screen answers with HTTP 200', status === 200, 'HTTP ' + status);
		if (status !== 200) { await page.close(); continue; }

		const o = await overflow(page);
		result.overflow = o;
		check('no horizontal scrolling of the page', o.scrollWidth <= o.viewport + 1 && !o.offenders.length,
			`document ${o.scrollWidth} px wide at a ${o.viewport} px viewport${o.offenders.length ? '; outside a scroll region: ' + o.offenders.join(', ') : ''}`);

		const rs = await regions(page);
		result.regions = rs;
		check(`at least ${screen.minRegions} scroll region(s) on the screen`, rs.length >= screen.minRegions, rs.length + ' found');
		for (const r of rs) {
			check(`region "${r.label}" is role="region" with tabindex="0" and an aria-label`, r.role === 'region' && r.tabindex === '0' && r.label !== '',
				`role=${r.role} tabindex=${r.tabindex} aria-label="${r.label}"`);
		}
		const reached = await keyboardWalk(page, rs.length);
		for (const r of rs) {
			const f = reached.get(r.index);
			check(`region "${r.label}" is reached with Tab`, !!f);
			if (!f) continue;
			check(`region "${r.label}" shows a visible focus indicator`, !!f.focusVisible);
			if (f.scrollable) check(`region "${r.label}" scrolls with the arrow keys`, !!f.scrolled);
		}

		const a = await axe(page, '#wpbody-content');
		result.axe = a;
		result.baseline = baseline.violations;
		const threshold = FAIL_ON === 'none' ? -1 : ORDER.indexOf(FAIL_ON);
		const severe = a.violations.filter((v) => ORDER.indexOf(v.impact) <= threshold);
		check(`axe: no violation at or above "${FAIL_ON}"`, !severe.length, severe.map((v) => `${v.impact} ${v.id} ×${v.nodes.length}`).join(', '));
		// New = rule + element pair that axe does not report at 1280 px (same DOM, so the selectors are stable).
		const fresh = a.violations.flatMap((v) => v.nodes.filter((n) => !known.has(key(v, n))).map((n) => `${v.impact} ${v.id}: ${n.target}`));
		check('axe: no violation that the screen does not have at 1280 px', !fresh.length, fresh.slice(0, 8).join('; '));
		for (const v of a.violations) {
			console.log(`    [${v.impact}] ${v.id} – ${v.help}`);
			v.nodes.slice(0, 3).forEach((n) => console.log('        ' + n.target + '  ' + n.html.replace(/\s+/g, ' ').slice(0, 140)));
		}
		await page.close();
	}
	await browser.close();

	fs.mkdirSync(REPORT_DIR, { recursive: true });
	const file = path.join(REPORT_DIR, 'narrow-' + new Date().toISOString().replace(/[:.]/g, '-') + '.json');
	fs.writeFileSync(file, JSON.stringify(results, null, 2));
	console.log(`\n${failures ? failures + ' check(s) failed' : 'all checks passed'} – report: ${file}`);
	process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
