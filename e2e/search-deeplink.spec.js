// @ts-check
/**
 * Search deep link — IN-02/BE-12 contract.
 *
 * `AudioSearchProvider` deep-links collection hits into the web app as
 * `/apps/audiocheck/browse?q=<title>` (decision 20261220-s7-platform-presence:
 * "reading `?q=` in js/app.js and feeding the in-app search store"). On load
 * the app must seed `AudioCheckGlobalSearch` with the query so the global
 * search field carries it and the landing view filters by it.
 */
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { login, resolveE2eCreds } = require('../tests/e2e/helpers/auth.js');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const BROWSE = `${BASE}/apps/audiocheck/browse`;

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

test.describe('search deep link', () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!hasAnyCreds(), 'Requires NC_* / E2E_* credentials or .auth/storage-state.json');
		await ensureAuthed(page);
	});

	test('?q= seeds the global search field and the search store', async ({ page }) => {
		const term = 'e2e deeplink probe';
		await page.goto(`${BROWSE}?q=${encodeURIComponent(term)}`, { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('#ac-main-content[data-ac-view="browse"]', { state: 'attached', timeout: 30_000 });

		const input = page.locator('#ac-global-search-input');
		await expect(input, 'global search input must render on the browse view').toBeVisible({ timeout: 15_000 });
		await expect(input, 'the deep-linked query must land in the search field').toHaveValue(term);

		// The store — not only the field — must hold the query; the debounced
		// query is what the view actually filters by (DEBOUNCE_MS = 350).
		await expect
			.poll(
				() => page.evaluate(() => window.AudioCheckGlobalSearch?.getQuery() || ''),
				{ timeout: 10_000 },
			)
			.toBe(term);
		await expect
			.poll(
				() => page.evaluate(() => window.AudioCheckGlobalSearch?.getDebouncedQuery() || ''),
				{ timeout: 10_000 },
			)
			.toBe(term);
	});
});
