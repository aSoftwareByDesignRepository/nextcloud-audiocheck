// @ts-check
/**
 * Shared plumbing for the AudioCheck screenshot matrix + axe matrix.
 *
 * - `waitForSurface` is the deterministic readiness contract: the declared
 *   shell selector is visible, the SPA reports the expected `data-ac-view`,
 *   fonts are loaded and the main region's DOM signature stopped changing
 *   (three identical polls) before a capture or an axe scan.
 * - `setUserTheme` flips the real Nextcloud user theme through the theming
 *   OCS endpoint (the same mechanism a user's settings toggle uses) and is
 *   always paired with `resetUserTheme`. Only the matrix capture uses it; it
 *   runs alone under the shared-instance lock.
 * - `applyThemeClass` emulates a theme on one page without persisting it
 *   (same classes/attributes Nextcloud itself sets) for the axe matrix so it
 *   can run in the regular parallel pool without touching shared user state.
 */
const fs = require('fs');
const path = require('path');

const E2E_DIR = path.resolve(__dirname, '..');
const APP_ROOT = path.resolve(E2E_DIR, '..');
const WORKSPACE_ROOT = path.resolve(APP_ROOT, '../../..');

const MANIFEST = JSON.parse(fs.readFileSync(path.join(E2E_DIR, 'screenshot-matrix.json'), 'utf8'));
const ARTIFACT_ROOT = path.join(WORKSPACE_ROOT, '.cursor', 'atlas-farm-v3', 'artifacts', 'audiocheck');
const OUT_DIR = path.join(ARTIFACT_ROOT, MANIFEST.outDir);

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const APP = '/apps/audiocheck';

/** @param {string} p manifest path (already absolute to the host) */
function appUrl(p) {
	return BASE + (p.startsWith('/') ? p : `/${p}`);
}

/** Resolve the `{playlistId}` placeholder (capture seeds a playlist, axe uses Favorites). */
function resolveSurfacePath(surface, playlistId) {
	let p = surface.path;
	if (p.includes('{playlistId}')) {
		p = p.replace('{playlistId}', String(playlistId));
	}
	return p;
}

/**
 * Wait until the surface is the right page and stopped mutating.
 * @param {import('@playwright/test').Page} page
 * @param {{id: string, ready?: string, view?: string}} surface
 */
async function waitForSurface(page, surface) {
	const ready = surface.ready || '#ac-main-content';
	await page.waitForSelector(ready, { state: 'visible', timeout: 30_000 });
	if (surface.view) {
		await page.waitForFunction(
			(view) => {
				const el = document.querySelector('#ac-main-content');
				return !!el && el.getAttribute('data-ac-view') === view;
			},
			surface.view,
			{ timeout: 30_000 },
		);
	}
	await page.evaluate(async () => {
		if (document.fonts && document.fonts.ready) {
			await document.fonts.ready;
		}
	});
	await waitForSettled(page, ready);
}

/**
 * DOM-signature stability: same element count + same markup length for three
 * consecutive 250 ms polls. No fixed sleep, fails loudly on a churning page.
 * @param {import('@playwright/test').Page} page
 * @param {string} selector
 */
async function waitForSettled(page, selector) {
	await page.waitForFunction(
		(sel) => {
			const el = document.querySelector(sel);
			if (!el) {
				return false;
			}
			const sig = `${el.querySelectorAll('*').length}:${el.innerHTML.length}`;
			const w = /** @type {any} */ (window);
			if (w.__acSettleSig === sig) {
				w.__acSettleHits = (w.__acSettleHits || 0) + 1;
			} else {
				w.__acSettleSig = sig;
				w.__acSettleHits = 0;
			}
			return w.__acSettleHits >= 2;
		},
		selector,
		{ polling: 250, timeout: 30_000 },
	);
}

const THEMES = ['light', 'dark', 'light-highcontrast', 'dark-highcontrast'];

/**
 * Enable exactly one user theme through the theming OCS API and reload.
 * `light` is the instance default, so it is reached by deleting all themes.
 * @param {import('@playwright/test').Page} page
 * @param {'light'|'dark'|'light-highcontrast'|'dark-highcontrast'} themeId
 */
async function setUserTheme(page, themeId) {
	const problems = await page.evaluate(async ({ target, all }) => {
		const token = (window.OC && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const headers = { requesttoken: token, 'OCS-APIRequest': 'true', Accept: 'application/json' };
		const failures = [];
		for (const id of all) {
			const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${id}`, {
				method: 'DELETE', credentials: 'same-origin', headers,
			});
			if (!res.ok && res.status !== 400) {
				failures.push(`disable ${id}: HTTP ${res.status}`);
			}
		}
		if (target !== 'light') {
			const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${target}/enable`, {
				method: 'PUT', credentials: 'same-origin', headers,
			});
			if (!res.ok && res.status !== 400) {
				failures.push(`enable ${target}: HTTP ${res.status}`);
			}
		}
		return failures;
	}, { target: themeId, all: THEMES });
	if (problems.length > 0) {
		throw new Error(`theme switch to "${themeId}" failed: ${problems.join('; ')}`);
	}
	const url = page.url();
	await page.goto(url, { waitUntil: 'domcontentloaded' });
	if (themeId === 'light') {
		await page.waitForSelector('body[data-theme-default], body[data-theme-light]', { timeout: 15_000 });
	} else {
		await page.waitForSelector(`body[data-theme-${themeId}]`, { timeout: 15_000 });
	}
}

/** @param {import('@playwright/test').Page} page */
async function resetUserTheme(page) {
	const problems = await page.evaluate(async (all) => {
		const token = (window.OC && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const headers = { requesttoken: token, 'OCS-APIRequest': 'true', Accept: 'application/json' };
		const failures = [];
		for (const id of all) {
			const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${id}`, {
				method: 'DELETE', credentials: 'same-origin', headers,
			});
			if (!res.ok && res.status !== 400) {
				failures.push(`disable ${id}: HTTP ${res.status}`);
			}
		}
		return failures;
	}, THEMES);
	if (problems.length > 0) {
		throw new Error(`theme reset failed: ${problems.join('; ')}`);
	}
	await page.goto(page.url(), { waitUntil: 'domcontentloaded' });
}

/**
 * Switch the fixture user's account language through the provisioning user
 * edit API (same write the personal-info settings form performs). Used for
 * the `longest` matrix state: the app's reference long-locale is German.
 * Always paired with resetUserLanguage. The fixture user must be an admin —
 * self-editing language via this endpoint requires it.
 * @param {import('@playwright/test').Page} page
 * @param {string} lang two-letter code, e.g. 'de' | 'en'
 */
async function setUserLanguage(page, lang) {
	const res = await page.evaluate(async (target) => {
		const token = (window.OC && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const uid = (window.OC && window.OC.getCurrentUser && window.OC.getCurrentUser().uid)
			|| document.querySelector('head[data-user]')?.getAttribute('data-user')
			|| '';
		if (!uid) {
			return { status: 0, error: 'no current user in page' };
		}
		const r = await fetch(`/ocs/v2.php/cloud/users/${encodeURIComponent(uid)}`, {
			method: 'PUT',
			credentials: 'same-origin',
			headers: {
				requesttoken: token,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/x-www-form-urlencoded',
			},
			body: `key=language&value=${encodeURIComponent(target)}`,
		});
		return { status: r.status };
	}, lang);
	if (res.status !== 200) {
		throw new Error(`language switch to "${lang}" failed: ${res.error || `HTTP ${res.status}`}`);
	}
	await page.goto(page.url(), { waitUntil: 'domcontentloaded' });
}

/** @param {import('@playwright/test').Page} page */
async function resetUserLanguage(page) {
	await setUserLanguage(page, 'en');
}

/**
 * Emulate one Nextcloud user theme on the current page without persisting it
 * (classes/attributes are exactly what the server emits for that theme).
 * @param {import('@playwright/test').Page} page
 * @param {'light'|'dark'|'light-highcontrast'|'dark-highcontrast'} themeId
 */
async function applyThemeClass(page, themeId) {
	await page.evaluate((id) => {
		const body = document.body;
		[
			'theme--light', 'theme--dark', 'theme--dark-highcontrast', 'theme--light-highcontrast',
		].forEach((c) => body.classList.remove(c));
		[
			'data-theme-default', 'data-theme-light', 'data-theme-dark',
			'data-theme-dark-highcontrast', 'data-theme-light-highcontrast',
		].forEach((a) => body.removeAttribute(a));
		if (id === 'light') {
			body.classList.add('theme--light');
			body.setAttribute('data-theme-light', 'true');
			body.setAttribute('data-themes', 'default');
		} else if (id === 'dark') {
			body.classList.add('theme--dark');
			body.setAttribute('data-theme-dark', 'true');
			body.setAttribute('data-themes', 'dark');
		} else if (id === 'light-highcontrast') {
			body.classList.add('theme--light', 'theme--light-highcontrast');
			body.setAttribute('data-theme-light-highcontrast', 'true');
			body.setAttribute('data-themes', 'light-highcontrast');
		} else {
			body.classList.add('theme--dark', 'theme--dark-highcontrast');
			body.setAttribute('data-theme-dark-highcontrast', 'true');
			body.setAttribute('data-themes', 'dark-highcontrast');
		}
		document.documentElement.style.colorScheme = id.includes('dark') ? 'dark' : 'light';
	}, themeId);
}

module.exports = {
	MANIFEST,
	OUT_DIR,
	ARTIFACT_ROOT,
	BASE,
	APP,
	appUrl,
	resolveSurfacePath,
	waitForSurface,
	waitForSettled,
	setUserTheme,
	resetUserTheme,
	setUserLanguage,
	resetUserLanguage,
	applyThemeClass,
};
