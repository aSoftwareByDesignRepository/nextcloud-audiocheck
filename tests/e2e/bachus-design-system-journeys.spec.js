// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { login, credsFromEnv, resolveE2eCreds } = require('./helpers/auth.js');
const { appT } = require('./helpers/i18n.js');

/** Escape a translated string for exact-match regex use. */
const escRe = (s) => String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/**
 * Bachus user-journey + axe gauntlet for design-system AudioCheck.
 * Covers home → library → settings autosave chrome → app-settings access mode.
 */

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '');

function hasAnyCreds() {
	return !!(
		process.env.NC_ADMIN_USER
		|| process.env.E2E_USER
		|| fs.existsSync(path.join(__dirname, '..', '..', '.auth', 'storage-state.json'))
	);
}

/**
 * @param {import('@playwright/test').Page} page
 */
async function ensureAuthed(page) {
	if (process.env.NC_ADMIN_USER || process.env.E2E_USER) {
		await login(page, resolveE2eCreds('ADMIN'));
	}
}

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} route
 */
async function gotoApp(page, route) {
	await page.goto(`${BASE}${route}`, { waitUntil: 'domcontentloaded' });
	await expect(page.locator('#app-content.ac-app')).toBeVisible({ timeout: 30000 });
	await expect(page.locator('#ac-main-content')).toBeVisible({ timeout: 30000 });
}

test.describe('Bachus design-system journeys', () => {
	test.skip(!hasAnyCreds(), 'No Nextcloud credentials / storage state for e2e');

	test.beforeEach(async ({ page }) => {
		await ensureAuthed(page);
	});

	test('core chrome landmarks are present and keyboard-reachable', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/');
		await expect(page.locator('.ac-skip-link')).toHaveCount(1);
		await expect(page.locator('#ac-live-region')).toHaveCount(1);
		await expect(page.locator('#ac-alert-region')).toHaveCount(1);
		await expect(page.locator('#ac-page-title')).toBeVisible();
		await expect(page.locator('#ac-main-content')).toBeVisible();
		await expect(page.locator('.ac-breadcrumb__item--current')).toBeVisible();

		await page.keyboard.press('Tab');
		// Skip link or first focusable control must receive focus without trapping.
		const focused = await page.evaluate(() => {
			const el = document.activeElement;
			return el ? (el.id || el.className || el.tagName) : '';
		});
		expect(String(focused).length).toBeGreaterThan(0);
	});

	test('settings autosave chrome replaces Save button', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/settings');
		await expect(page.locator('[data-ac-autosave="prefs"]')).toBeVisible({ timeout: 30000 });
		// Locale-safe: resolve through the app's own t() (fixture may not be en/de).
		await expect(page.locator('#ac-prefs-autosave')).toContainText(await appT(page, 'Changes save automatically.'));
		const saveRe = new RegExp(`^\\s*${escRe(await appT(page, 'Save'))}\\s*$`, 'i');
		await expect(page.locator('button', { hasText: saveRe })).toHaveCount(0);
		await expect(page.locator('.ac-settings-page > .ac-disclosure > .ac-disclosure__summary')).toBeVisible();
		await page.locator('.ac-settings-page > .ac-disclosure > .ac-disclosure__summary').click();
		await expect(page.locator('.ac-controls-ref__list')).toBeVisible();
		await expect(page.locator('.ac-shortcuts__list')).toBeVisible();
	});

	test('app-settings multipage: access mode, scoped save, section URLs', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/app-settings');
		await expect(page).toHaveURL(/\/apps\/audiocheck\/app-settings\/access\/?$/);
		const settingsParent = page.locator('[data-ac-nav-id="app-settings"]');
		const settingsChildren = settingsParent.locator(':scope > .ac-nav__children');
		await expect(settingsParent).toHaveClass(/is-expanded/);
		await expect(settingsParent.locator(':scope > .ac-nav__link')).toHaveAttribute('aria-expanded', 'true');
		await expect(settingsChildren).toBeVisible();
		await expect(settingsChildren).not.toHaveAttribute('hidden', '');

		await expect(page.locator('.ac-settings-chips')).toBeVisible({ timeout: 30000 });
		await expect(page.locator('.ac-access-mode')).toBeVisible();
		await expect(page.locator('button', { hasText: await appT(page, 'Save access') })).toBeVisible();

		const openRadio = page.locator('input[name="ac-access-mode"][value="open"]');
		const restrictedRadio = page.locator('input[name="ac-access-mode"][value="restricted"]');
		await expect(openRadio).toBeVisible();
		await expect(restrictedRadio).toBeVisible();

		await openRadio.check();
		await expect(page.locator('[data-ac-access-allowlists]')).toBeHidden();

		await restrictedRadio.check();
		await expect(page.locator('[data-ac-access-allowlists]')).toBeVisible();

		await page.locator('[data-ac-settings-chip="admins"]').click();
		await expect(page).toHaveURL(/\/apps\/audiocheck\/app-settings\/admins\/?$/);
		await expect(page.locator('#ac-settings-admins')).toBeVisible();
		await expect(page.locator('#ac-settings-access')).toHaveCount(0);
		await expect(page.locator('button', { hasText: await appT(page, 'Save admins') })).toBeVisible();
		await expect(settingsParent).toHaveClass(/is-expanded/);

		await page.locator('[data-ac-settings-chip="support"]').click();
		await expect(page).toHaveURL(/\/apps\/audiocheck\/app-settings\/support\/?$/);
		await expect(page.locator('#ac-settings-support')).toBeVisible();
		// raw_placeholder_rendered regression: the shared support-us intro must
		// name the app — OC.L10N never substitutes sprintf %s, so a raw
		// placeholder here means the post-lookup substitution broke again.
		const intro = page.locator('.ac-support-us__intro');
		await expect(intro).toBeVisible();
		await expect(intro).toContainText('AudioCheck');
		await expect(intro).not.toContainText('%s');
		await expect(page.locator('[data-ac-settings-savebar]')).toHaveCount(0);
	});

	test('app-settings nav children collapse when leaving settings', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/app-settings/access');
		const settingsParent = page.locator('[data-ac-nav-id="app-settings"]');
		const settingsChildren = settingsParent.locator(':scope > .ac-nav__children');
		await expect(settingsParent).toHaveClass(/is-expanded/);
		await expect(settingsChildren).toBeVisible();

		await page.locator('[data-ac-nav-id="home"] > .ac-nav__link').click();
		await expect(page).toHaveURL(/\/apps\/audiocheck\/?$/);
		await expect(settingsParent).not.toHaveClass(/is-expanded/);
		await expect(settingsParent.locator(':scope > .ac-nav__link')).toHaveAttribute('aria-expanded', 'false');
		await expect(settingsChildren).toBeHidden();
	});

	test('now-playing advanced options stay behind disclosure', async ({ page }) => {
		// The advanced-options section only renders once a track is loaded
		// (paintNow appends it when AudioCheckPlayer.getCurrentTrack() is set;
		// the empty state paints a continue/recovery surface instead). Seed a
		// session snapshot so the bootstrap restores a queue deterministically —
		// no media file or library scan needed. The stream URL 404s harmlessly:
		// passive restores skip the error cascade (see player.js error listener).
		await page.addInitScript(() => {
			try {
				sessionStorage.removeItem('audiocheck_global_player_dismissed');
				sessionStorage.setItem('audiocheck_playback_session', JSON.stringify({
					v: 1,
					savedAt: Date.now(),
					index: 0,
					positionMs: 0,
					playing: false,
					speed: 1,
					shuffle: false,
					repeatMode: 'off',
					queue: [{
						fileId: 424242,
						title: 'E2E fixture track',
						fileName: 'e2e-fixture.mp3',
						artist: 'Atlas Farm',
						album: 'Journeys',
						unavailable: false,
					}],
				}));
			} catch (_) { /* sessionStorage unavailable — test will fail visibly */ }
		});
		await gotoApp(page, '/apps/audiocheck/now-playing');
		await expect(page.locator('.ac-now-advanced > .ac-disclosure__summary, .ac-now-advanced > summary')).toBeVisible({ timeout: 30000 });
		await expect(page.locator('#ac-shuffle-row')).toBeHidden();
		await page.locator('.ac-now-advanced > .ac-disclosure__summary, .ac-now-advanced > summary').click();
		await expect(page.locator('#ac-shuffle-row')).toBeVisible();
		await expect(page.locator('.ac-now-sleep-details')).toHaveCount(0);
		await expect(page.locator('.ac-now-field--sleep')).toBeVisible();
		await expect(page.locator('#ac-now-volume, [id^="ac-now-volume"]')).toHaveCount(0);
	});

	test('home quick actions are not card-boxed', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/');
		const quick = page.locator('.ac-home-quick').first();
		await expect(quick).toBeVisible({ timeout: 30000 });
		const boxed = await quick.evaluate((node) => node.classList.contains('ac-card'));
		expect(boxed).toBeFalsy();
	});

	test('playlists page keeps full-size row actions when playlists exist', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/playlists');
		await expect(page.locator('#ac-main-content')).toBeVisible({ timeout: 30000 });
		const action = page.locator('.ac-playlist-group__action').first();
		if (await action.count()) {
			const box = await action.boundingBox();
			expect(box).not.toBeNull();
			expect(box.height).toBeGreaterThanOrEqual(44);
		}
	});

	test('native dialog confirm and cancel paths both execute', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/now-playing');
		await page.evaluate(() => {
			window.__acConfirmHit = false;
			AudioCheckComponents.confirmDialog({
				title: 'Atlas confirm',
				message: 'Press confirm or cancel',
				confirmLabel: 'Clear queue',
				cancelLabel: 'Cancel',
				danger: true,
				onConfirm: () => { window.__acConfirmHit = true; },
			});
		});
		await expect(page.locator('dialog.ac-native-dialog[open]')).toBeVisible({ timeout: 10000 });
		await page.locator('dialog.ac-native-dialog .ac-modal__actions .ac-btn:not(.ac-btn--danger):not(.ac-btn--primary), dialog.ac-native-dialog .ac-modal__close').first().click();
		await expect(page.locator('dialog.ac-native-dialog[open]')).toHaveCount(0);
		expect(await page.evaluate(() => window.__acConfirmHit)).toBe(false);

		await page.evaluate(() => {
			window.__acConfirmHit = false;
			AudioCheckComponents.confirmDialog({
				title: 'Atlas confirm',
				message: 'Press confirm or cancel',
				confirmLabel: 'Clear queue',
				cancelLabel: 'Cancel',
				danger: true,
				onConfirm: () => { window.__acConfirmHit = true; },
			});
		});
		await expect(page.locator('dialog.ac-native-dialog[open]')).toBeVisible({ timeout: 10000 });
		await page.locator('dialog.ac-native-dialog .ac-modal__actions .ac-btn--danger').first().click();
		await expect(page.locator('dialog.ac-native-dialog[open]')).toHaveCount(0);
		expect(await page.evaluate(() => window.__acConfirmHit)).toBe(true);
	});

	test('folder picker intro Cancel dismisses without Files picker', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/library');
		await page.evaluate(() => {
			if (window.AudioCheckFolderPicker && typeof AudioCheckFolderPicker.resetIntroPreference === 'function') {
				AudioCheckFolderPicker.resetIntroPreference();
			}
		});
		// Structural: js-ac-add-folder is the stable class on every add-folder CTA.
		const addBtn = page.locator('.js-ac-add-folder').first();
		await expect(addBtn).toBeVisible({ timeout: 30000 });
		await addBtn.click();
		const dlg = page.locator('dialog.ac-native-dialog[open]');
		await expect(dlg).toBeVisible({ timeout: 10000 });
		await page.locator('dialog.ac-native-dialog .ac-modal__close').first().click();
		await expect(page.locator('dialog.ac-native-dialog[open]')).toHaveCount(0);
	});

	test('music and browse recover with Try again chrome contract', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/music');
		await expect(page.locator('#ac-main-content')).toBeVisible();
		await expect(page.locator('.ac-media-library-page').first()).toBeVisible({ timeout: 30000 });
		await expect(page.locator('.ac-browse-tabs').first()).toBeVisible();

		await gotoApp(page, '/apps/audiocheck/browse');
		await expect(page.locator('.ac-facet-browse-page').first()).toBeVisible({ timeout: 30000 });
		await expect(page.locator('.ac-browse-tabs').first()).toBeVisible();
	});

	test('shell exposes locale timezone and skip lands on main-content', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/');
		const meta = await page.locator('#app-content.ac-app').evaluate((el) => ({
			lang: el.getAttribute('lang'),
			locale: el.getAttribute('data-ac-locale'),
			tz: el.getAttribute('data-ac-timezone'),
			skip: document.querySelector('.ac-skip-link')?.getAttribute('href'),
			mainId: document.getElementById('ac-main-content')?.id,
		}));
		expect(meta.lang).toBeTruthy();
		expect(meta.locale).toBeTruthy();
		expect(meta.tz).toBeTruthy();
		expect(meta.skip).toBe('#ac-main-content');
		expect(meta.mainId).toBe('ac-main-content');
	});

	test('library empty/recovery path stays one primary CTA', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/library');
		await expect(page.locator('#ac-main-content')).toBeVisible({ timeout: 30000 });
		const empty = page.locator('.ac-empty-state, .ac-empty').first();
		if (await empty.count()) {
			const primaries = empty.locator('.ac-btn--primary');
			const count = await primaries.count();
			expect(count).toBeLessThanOrEqual(1);
			const box = await empty.evaluate((node) => {
				const styles = window.getComputedStyle(node);
				return { border: styles.borderTopWidth, shadow: styles.boxShadow };
			});
			expect(box.border === '0px' || box.border === '').toBeTruthy();
			expect(box.shadow === 'none' || box.shadow === '').toBeTruthy();
		}
	});

	test('get-the-app: features are not links; play and actions are unmistakable buttons', async ({ page }) => {
		await gotoApp(page, '/apps/audiocheck/get-the-app');
		await expect(page.locator('.ac-get-app__play')).toBeVisible({ timeout: 30000 });
		await expect(page.locator('.ac-get-app__feature')).toHaveCount(5);
		const featureTags = await page.locator('.ac-get-app__feature').evaluateAll((nodes) => nodes.map((n) => n.tagName));
		expect(featureTags.every((t) => t === 'LI')).toBeTruthy();
		await expect(page.locator('a.ac-get-app__feature')).toHaveCount(0);
		await expect(page.locator('a.ac-get-app__play')).toHaveCount(1);
		const playBox = await page.locator('a.ac-get-app__play').boundingBox();
		expect(playBox).not.toBeNull();
		expect(playBox.height).toBeGreaterThanOrEqual(44);

		const actionCount = await page.locator('a.ac-get-app__action').count();
		expect(actionCount).toBeGreaterThanOrEqual(1);
		const actionStyles = await page.locator('a.ac-get-app__action').first().evaluate((el) => {
			const s = window.getComputedStyle(el);
			return {
				cursor: s.cursor,
				borderWidth: s.borderTopWidth,
				background: s.backgroundColor,
			};
		});
		expect(actionStyles.cursor).toBe('pointer');
		expect(Number.parseFloat(actionStyles.borderWidth)).toBeGreaterThanOrEqual(2);

		const featureStyles = await page.locator('.ac-get-app__feature').first().evaluate((el) => {
			const s = window.getComputedStyle(el);
			return { cursor: s.cursor, borderRadius: s.borderRadius };
		});
		expect(featureStyles.cursor).toBe('default');

		const results = await new AxeBuilder({ page })
			.withTags(['wcag2a', 'wcag2aa', 'wcag21aa'])
			.disableRules(['color-contrast'])
			.analyze();
		const blockers = results.violations.filter((v) => v.impact === 'critical' || v.impact === 'serious');
		expect(blockers, JSON.stringify(blockers.map((v) => v.id))).toEqual([]);
	});

	test('axe serious/critical = 0 on primary Bachus routes', async ({ page }) => {
		const routes = [
			'/apps/audiocheck/',
			'/apps/audiocheck/library',
			'/apps/audiocheck/settings',
			'/apps/audiocheck/app-settings/access',
			'/apps/audiocheck/app-settings/support',
			'/apps/audiocheck/get-the-app',
			'/apps/audiocheck/now-playing',
		];
		for (const route of routes) {
			await gotoApp(page, route);
			await page.waitForTimeout(400);
			const results = await new AxeBuilder({ page })
				.withTags(['wcag2a', 'wcag2aa', 'wcag21aa'])
				.disableRules(['color-contrast']) // theme matrix covered in theme-responsive-a11y
				.analyze();
			const blockers = results.violations.filter((v) => v.impact === 'critical' || v.impact === 'serious');
			expect(blockers, `axe blockers on ${route}: ${JSON.stringify(blockers.map((v) => v.id))}`).toEqual([]);
		}
	});

	test('mobile viewport keeps giant menu target and no horizontal page scroll', async ({ page }) => {
		await page.setViewportSize({ width: 375, height: 812 });
		await gotoApp(page, '/apps/audiocheck/');
		const toggle = page.locator('#ac-nav-toggle');
		await expect(toggle).toBeVisible();
		const box = await toggle.boundingBox();
		expect(box).not.toBeNull();
		expect(box.height).toBeGreaterThanOrEqual(44);
		const overflowX = await page.evaluate(() => {
			const root = document.scrollingElement || document.documentElement;
			return root.scrollWidth - root.clientWidth;
		});
		expect(overflowX).toBeLessThanOrEqual(1);
	});
});
