// @ts-check
/**
 * Search deep link hardening — IN-02/BE-12.
 *
 * The `?q=` deep link is attacker-influencable input (it comes from unified
 * search result URLs, which can be shared/drafted). Two properties:
 *
 *  1. An HTML/JS payload lands in the search field as an inert *string* —
 *     never parsed as markup, never executed. The search value is set via the
 *     DOM `.value` property, so no element can spring from it.
 *  2. An overlong query at 320 px must not push the shell wider than the
 *     viewport (the search input lives in the page header — an unclamped
 *     value is a horizontal-scroll vector).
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

/** @param {import('@playwright/test').Page} page */
async function assertNoHorizontalOverflow(page) {
	const overflow = await page.evaluate(() => {
		const root = document.querySelector('#app-content.ac-app') || document.body;
		const main = document.getElementById('ac-main-content');
		const shell = document.querySelector('#app-content-wrapper.ac-shell, .ac-shell');
		return {
			rootOverflow: root.scrollWidth > root.clientWidth + 2,
			mainOverflow: main ? main.scrollWidth > main.clientWidth + 2 : false,
			shellOverflow: shell ? shell.scrollWidth > shell.clientWidth + 2 : false,
			docOverflow: document.documentElement.scrollWidth > window.innerWidth + 2,
		};
	});
	expect(overflow, JSON.stringify(overflow)).toMatchObject({
		rootOverflow: false,
		mainOverflow: false,
		shellOverflow: false,
		docOverflow: false,
	});
}

test.describe('search deep link hardening', () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!hasAnyCreds(), 'Requires NC_* / E2E_* credentials or .auth/storage-state.json');
		await ensureAuthed(page);
	});

	test('XSS payload in ?q= renders inert as a search string', async ({ page }) => {
		const payload = '"><img src=x onerror="window.__acXssProbe=1">';
		await page.goto(`${BROWSE}?q=${encodeURIComponent(payload)}`, { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('#ac-main-content[data-ac-view="browse"]', { state: 'attached', timeout: 30_000 });

		const input = page.locator('#ac-global-search-input');
		await expect(input).toBeVisible({ timeout: 15_000 });
		// The payload survives verbatim — as a value, not as markup.
		await expect(input).toHaveValue(payload);

		// Nothing executed and nothing was injected into the DOM.
		const probe = await page.evaluate(() => window.__acXssProbe);
		expect(probe, 'deep-link payload must never execute').toBeUndefined();
		const injected = await page.evaluate(() => document.querySelectorAll('[onerror]').length);
		expect(injected, 'no onerror handler may be injected anywhere').toBe(0);
	});

	test('long query at 320px causes no horizontal scroll', async ({ page }) => {
		const longQuery = 'ausufernde sammlung mit einem sehr langen titel '.repeat(6).trim();
		expect(longQuery.length).toBeGreaterThan(200);
		await page.setViewportSize({ width: 320, height: 800 });
		await page.goto(`${BROWSE}?q=${encodeURIComponent(longQuery)}`, { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('#ac-main-content[data-ac-view="browse"]', { state: 'attached', timeout: 30_000 });

		const input = page.locator('#ac-global-search-input');
		await expect(input).toBeVisible({ timeout: 15_000 });
		await expect(input).toHaveValue(longQuery);
		await assertNoHorizontalOverflow(page);
	});
});
