// @ts-check
/**
 * ATLAS screenshot-matrix capture (design-system checklist §VISUAL gate).
 *
 * Drives every surface declared in e2e/screenshot-matrix.json through the
 * viewport × theme grid and writes PNGs into
 * .cursor/atlas-farm-v3/artifacts/audiocheck/craft/web/. The companion gate
 * .cursor/atlas-farm-v3/scripts/check-screenshot-matrix.py verifies
 * completeness — a declared cell without a real PNG fails the craft stage.
 *
 * Per-cell contract (beyond "file exists"): the declared view id must render,
 * the page must carry a non-empty title, and the decoded pixels must not be a
 * blank/error frame (helpers/png-sanity.js). The family gate is presence-only
 * by design; this spec is the honest half that proves each PNG has content.
 *
 * Themes: light cells run first, then the fixture user's theme is flipped to
 * dark through the real theming OCS endpoint (same mechanism the settings
 * toggle uses) and the desktop dark cells are captured; the theme is always
 * restored. Because the flip persists shared user state, this spec is a
 * STATEFUL spec in playwright.config.js — it runs serialized after the
 * parallel pool under the shared-instance lease from global-setup.
 *
 * Run (from the app dir):
 *   npx playwright test e2e/capture-screenshot-matrix.spec.js --project=stateful-1 --no-deps
 */
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const {
	MANIFEST,
	OUT_DIR,
	appUrl,
	resolveSurfacePath,
	waitForSurface,
	setUserTheme,
	resetUserTheme,
	setUserLanguage,
	resetUserLanguage,
} = require('./helpers/matrix.js');
const { pngStats } = require('./helpers/png-sanity.js');
const { login, resolveE2eCreds } = require('../tests/e2e/helpers/auth.js');

const APP = '/apps/audiocheck';
const API = `${APP}/api`;

fs.mkdirSync(OUT_DIR, { recursive: true });

const fixtures = { playlistId: 0, createdPlaylistId: 0 };
const shots = [];
const failures = [];

function hasAnyCreds() {
	return !!(
		process.env.NC_ADMIN_USER
		|| process.env.E2E_USER
		|| fs.existsSync(path.join(__dirname, '..', '.auth', 'storage-state.json'))
	);
}

async function ensureAuthed(page) {
	if (process.env.NC_ADMIN_USER || process.env.E2E_USER) {
		await login(page, resolveE2eCreds('ADMIN'));
	}
}

/** Session-authed JSON call executed inside the logged-in page. */
async function api(page, url, method = 'GET', body) {
	return page.evaluate(async ({ url, method, body }) => {
		const token =
			(typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const headers = { Accept: 'application/json', requesttoken: token, 'OCS-APIRequest': 'true' };
		const init = { method, credentials: 'same-origin', headers };
		if (body !== undefined) {
			headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify(body);
		}
		const res = await fetch(url, init);
		let data = null;
		try { data = await res.json(); } catch { data = null; }
		return { status: res.status, data };
	}, { url, method, body });
}

/**
 * The playlist-detail surface needs a real numeric playlist id. Reuse an
 * existing row when the fixture user already has one; otherwise create a
 * timestamped fixture playlist through the app's own API and remember it so
 * the teardown can delete exactly what this run created.
 */
async function resolvePlaylistFixture(page) {
	const list = await api(page, `${API}/playlists`);
	const existing = (list.data?.playlists || []).find((p) => Number.isInteger(p.id));
	if (existing) {
		fixtures.playlistId = existing.id;
		return;
	}
	const name = `E2E matrix capture ${new Date().toISOString()}`;
	const created = await api(page, `${API}/playlists`, 'POST', { name });
	fixtures.playlistId = created.data?.playlist?.id || 0;
	fixtures.createdPlaylistId = fixtures.playlistId;
}

/** Delete the fixture playlist this run created (never a pre-existing one). */
async function cleanupPlaylistFixture(browser) {
	if (!fixtures.createdPlaylistId) {
		return;
	}
	const statePath = process.env.E2E_STORAGE_STATE
		|| path.join(__dirname, '..', '.auth', 'storage-state.json');
	if (!fs.existsSync(statePath)) {
		return;
	}
	const context = await browser.newContext({ storageState: statePath });
	const page = await context.newPage();
	try {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await api(page, `${API}/playlists/${fixtures.createdPlaylistId}`, 'DELETE');
	} finally {
		await context.close();
	}
}

/**
 * One matrix cell: load the surface, assert view id + title, capture the PNG,
 * decode it and prove it is not a blank frame, then record the shot.
 */
async function captureCell(page, surface, state, vp, theme) {
	const themeSuffix = theme === 'dark' ? '-dark' : theme === 'hc' ? '-hc' : '';
	const cellName = `${surface.id} ${state} @${vp.name}${themeSuffix ? ' ' + theme : ''}`;
	const fileName = `${MANIFEST.prefix}-${surface.id}-${state}-${vp.name}${themeSuffix}.png`;
	try {
		await page.setViewportSize({ width: vp.width, height: vp.height });
		const url = appUrl(resolveSurfacePath(surface, fixtures.playlistId));
		await page.goto(url, { waitUntil: 'domcontentloaded' });
		await waitForSurface(page, surface);
		if (surface.view) {
			await expect(
				page.locator('#ac-main-content'),
				`${cellName}: wrong data-ac-view`,
			).toHaveAttribute('data-ac-view', surface.view);
		}
		const title = await page.title();
		expect(title.trim(), `${cellName}: empty document title`).not.toBe('');
		if (surface.view) {
			const heading = (await page.locator('#ac-page-title').textContent()) || '';
			expect(heading.trim(), `${cellName}: empty #ac-page-title`).not.toBe('');
		}
		const buf = await page.screenshot({ path: path.join(OUT_DIR, fileName) });
		const stats = pngStats(buf);
		expect(
			stats.sane,
			`${cellName}: decoded pixels look blank/error ` +
			`(uniqueColors=${stats.uniqueColors}, changedFraction=${stats.changedFraction})`,
		).toBe(true);
		shots.push({
			file: fileName,
			surface: surface.id,
			state,
			viewport: vp.name,
			theme,
		});
	} catch (err) {
		failures.push(`${cellName}: ${err && err.message ? err.message.split('\n')[0] : err}`);
	}
}

function writeManifest() {
	fs.mkdirSync(OUT_DIR, { recursive: true });
	// Merge with the existing record: a targeted re-capture (`-g`) must not
	// erase the shots a previous run produced — the file key is unique.
	const manifestPath = path.join(OUT_DIR, '_screenshot-matrix-manifest.json');
	const merged = new Map();
	try {
		const prev = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
		for (const shot of prev.shots || []) {
			merged.set(shot.file, shot);
		}
	} catch { /* no prior manifest — fresh record */ }
	for (const shot of shots) {
		merged.set(shot.file, shot);
	}
	fs.writeFileSync(
		manifestPath,
		JSON.stringify(
			{ lane: 'ds_chrome', stage: 'craft', spec: 'capture-screenshot-matrix', shots: [...merged.values()] },
			null,
			2,
		) + '\n',
	);
}

test.describe('SCREENSHOT_MATRIX capture', () => {
	test.describe.configure({ mode: 'serial' });
	test.setTimeout(30 * 60_000);

	test.beforeEach(async ({ page }) => {
		test.skip(!hasAnyCreds(), 'Requires NC_* / E2E_* credentials or .auth/storage-state.json');
		await ensureAuthed(page);
	});

	test('resolves the playlist fixture', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await resolvePlaylistFixture(page);
		expect(fixtures.playlistId, 'no playlist row and API seed failed').toBeGreaterThan(0);
	});

	// Cell failures are collected, not thrown: serial mode skips the rest of
	// the file on the first failed test, and the matrix exists to show what
	// DOES render — a broken surface must not blind the captures behind it.
	// `every declared cell was captured` at the bottom fails the run with the
	// collected list, so nothing is silently green.
	for (const surface of MANIFEST.surfaces) {
		test(`capture ${surface.id} (light)`, async ({ page }) => {
			for (const state of surface.states) {
				// 'longest' runs under the long-locale pass below, not here.
				if (state === 'longest') {
					continue;
				}
				for (const vp of MANIFEST.viewports) {
					await captureCell(page, surface, state, vp, 'light');
				}
			}
		});
	}

	test('switches the fixture user to dark theme', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await setUserTheme(page, 'dark');
	});

	for (const surface of MANIFEST.surfaces) {
		if (!surface.dark) {
			continue;
		}
		test(`capture ${surface.id} (dark)`, async ({ page }) => {
			// One themed cell per surface: primary state at desktop width.
			const vp = MANIFEST.viewports.find((v) => v.name === 'desktop');
			await captureCell(page, surface, surface.states[0], vp, 'dark');
		});
	}

	test('restores the fixture user theme', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await resetUserTheme(page);
	});

	// UX-06-AC-8: the matrix must also hold under the longest strings in
	// Light, Dark and High Contrast. 'longest' = the reference long-locale
	// (German) applied through the real provisioning user-edit API; 'hc' =
	// the real light-highcontrast user theme — never a CSS overlay.

	test('switches the fixture user to high-contrast theme', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await setUserTheme(page, 'light-highcontrast');
	});

	for (const surface of MANIFEST.surfaces) {
		if (!surface.hc) {
			continue;
		}
		test(`capture ${surface.id} (hc)`, async ({ page }) => {
			const vp = MANIFEST.viewports.find((v) => v.name === 'desktop');
			await captureCell(page, surface, 'current', vp, 'hc');
		});
	}

	test('switches the fixture user to the longest locale', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await setUserLanguage(page, 'de');
	});

	for (const surface of MANIFEST.surfaces) {
		if (!surface.hc) {
			continue;
		}
		test(`capture ${surface.id} (longest hc)`, async ({ page }) => {
			const vp = MANIFEST.viewports.find((v) => v.name === 'desktop');
			await captureCell(page, surface, 'longest', vp, 'hc');
		});
	}

	test('longest: back to light theme', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await resetUserTheme(page);
	});

	for (const surface of MANIFEST.surfaces) {
		test(`capture ${surface.id} (longest light)`, async ({ page }) => {
			for (const vp of MANIFEST.viewports) {
				await captureCell(page, surface, 'longest', vp, 'light');
			}
		});
	}

	test('longest: dark theme', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await setUserTheme(page, 'dark');
	});

	for (const surface of MANIFEST.surfaces) {
		if (!surface.darkAllStates) {
			continue;
		}
		test(`capture ${surface.id} (longest dark)`, async ({ page }) => {
			const vp = MANIFEST.viewports.find((v) => v.name === 'desktop');
			await captureCell(page, surface, 'longest', vp, 'dark');
		});
	}

	test('restores theme + locale', async ({ page }) => {
		await page.goto(`${APP}/`, { waitUntil: 'domcontentloaded' });
		await resetUserTheme(page);
		await resetUserLanguage(page);
	});

	test('every declared cell was captured', async () => {
		expect(failures, 'matrix cells failed:\n' + failures.join('\n')).toEqual([]);
	});

	test.afterAll(async ({ browser }) => {
		// Manifest lands even on partial failure: it is the honest record of
		// what was captured, and the family gate reports the missing cells.
		writeManifest();
		try {
			await cleanupPlaylistFixture(browser);
		} catch (err) {
			// eslint-disable-next-line no-console
			console.warn(`[matrix] playlist fixture cleanup failed: ${err && err.message}`);
		}
	});
});
