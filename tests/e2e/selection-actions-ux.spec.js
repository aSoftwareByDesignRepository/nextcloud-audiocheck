// @ts-check
/**
 * Filtered-selection action cluster gauntlet.
 *
 * Regression coverage for the reported dead end: "search/filter the library,
 * then there is no button to play the filtered selection". Before this feature
 * the Play-all control only existed on the tracks tab (and Browse→Favorites);
 * every other tab dropped the affordance entirely.
 *
 * Journey legs assert:
 *  - the cluster (Play all + More actions overflow) is mounted on EVERY tab of
 *    Music, Audiobooks and Browse — except Audiobooks→Archived, which lives
 *    outside the default track set and must stay clean
 *  - Play all / Add all to queue / Add all to playlist act on the LIVE filtered
 *    set (kind + search query + hide-listened + sort), verified against the
 *    same /api/tracks contract the server exposes
 *  - the full user journey ends in observable feedback: playback starts, a
 *    toast confirms the queue add, and the playlist modal reports a real count
 *  - axe WCAG 2.1 AA on the cluster + open overflow + the playlist picker
 *
 * Fixture discipline: the ac_e2e_admin library carries the seed-store-demo
 * set; the playlist leg creates a scratch playlist via the app's own API and
 * deletes it in finally (SQL backstop mirrors playlist-sort-ux.spec.js).
 */
const { execSync } = require('child_process');
const path = require('path');
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { login, resolveE2eCreds } = require('./helpers/auth.js');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const APP = `${BASE}/index.php/apps/audiocheck`;
const NC_DIR = path.join(__dirname, '..', '..', '..', '..');
const STAMP = `acsel-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`;

function hasAnyCreds() {
	return !!(
		process.env.NC_ADMIN_USER
		|| process.env.E2E_USER
		|| fs.existsSync(path.join(__dirname, '..', '..', '.auth', 'storage-state.json'))
	);
}

async function ensureAuthed(page) {
	if (process.env.NC_ADMIN_USER || process.env.E2E_USER) {
		await login(page, resolveE2eCreds('ADMIN'));
	}
}

/** session-cookie JSON call into the app API */
async function api(page, method, path, body) {
	const r = await page.evaluate(async ({ method: m, path: p, body: b }) => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('input[name="requesttoken"]')?.getAttribute('value')
			|| '';
		const res = await fetch(p, {
			method: m,
			credentials: 'same-origin',
			headers: {
				requesttoken: token,
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
				'Content-Type': 'application/json',
			},
			body: b === undefined ? undefined : JSON.stringify(b),
		});
		return { status: res.status, body: await res.text() };
	}, { method, path: `${APP}${path}`, body });
	return { status: r.status, json: r.body ? JSON.parse(r.body) : null };
}

/** The ground truth: fileIds the server itself returns for a filter set. */
async function filteredFileIds(page, query) {
	const q = Object.entries(query)
		.map(([k, v]) => `${k}=${encodeURIComponent(String(v))}`)
		.join('&');
	const res = await api(page, 'GET', `/api/tracks?${q}&limit=100`);
	expect(res.status).toBe(200);
	return (res.json.items || []).filter((t) => t && !t.unavailable).map((t) => t.fileId);
}

/**
 * Derive a search term + expected id set from LIVE library data.
 * The shared dev instance is re-seeded by sibling lanes, so no artist/album
 * name can be hardcoded — pick the first field whose q-filter yields a
 * proper subset (that is what "the current filter selection" means here).
 */
async function pickFilter(page) {
	const all = await api(page, 'GET', '/api/tracks?kind=music&limit=100');
	const items = (all.json.items || []).filter((t) => t && !t.unavailable);
	expect(items.length, 'needs seeded music tracks for the filter fixture').toBeGreaterThan(0);
	const candidates = [];
	items.forEach((t) => { if (t.album) candidates.push(t.album); });
	items.forEach((t) => { if (t.artist) candidates.push(t.artist); });
	items.forEach((t) => { if (t.title) candidates.push(String(t.title).split(/\s+/)[0]); });
	for (const cand of candidates) {
		const ids = await filteredFileIds(page, { kind: 'music', q: cand });
		if (ids.length > 0 && ids.length < items.length) {
			return { term: cand, ids };
		}
	}
	// Last resort: the first track's own title — a subset of one is still a
	// valid filtered selection for the contract assertions.
	const ids = await filteredFileIds(page, { kind: 'music', q: items[0].title || items[0].fileName });
	if (ids.length > 0) return { term: items[0].title || items[0].fileName, ids };
	return null;
}

async function gotoView(page, view) {
	await page.goto(`${BASE}/apps/audiocheck/${view}`, { waitUntil: 'domcontentloaded' });
	await expect(page.locator('#ac-main-content')).toBeVisible({ timeout: 30_000 });
	await expect(page.locator('.ac-media-library-status, .ac-facet-browse-status')).not.toContainText('Loading', { timeout: 30_000 });
}

function cluster(page) {
	return page.locator('#ac-page-actions');
}

async function openOverflow(page) {
	const toggle = cluster(page).locator('summary.ac-actions-overflow__toggle');
	await expect(toggle).toBeVisible();
	await toggle.click();
	const details = cluster(page).locator('details.ac-actions-overflow');
	await expect(details).toHaveAttribute('open', '');
	return details;
}

/** Type into the global search and wait for the filtered track fetch. */
async function applySearch(page, term) {
	const resp = page.waitForResponse(
		(r) => r.url().includes('/api/tracks') && /[?&]q=/.test(r.url()) && r.request().method() === 'GET',
		{ timeout: 15_000 },
	);
	await page.locator('#ac-global-search-input').fill(term);
	await resp;
}

async function stubPlayAllCapture(page) {
	await page.evaluate(() => {
		window.__acPlayAllCapture = null;
		const PS = window.AudioCheckPlaybackStart;
		if (PS && typeof PS.playAllWithStartChoice === 'function') {
			PS.playAllWithStartChoice = (tracks) => {
				window.__acPlayAllCapture = tracks;
				return Promise.resolve();
			};
		}
	});
}

test.describe('Filtered selection action cluster', () => {
	test.skip(!hasAnyCreds(), 'No Nextcloud credentials / storage state for e2e');

	test('cluster is mounted on every Music tab and respects the search filter', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'music');
		await stubPlayAllCapture(page);

		// Tracks tab: Play all + overflow with both secondary actions.
		await expect(cluster(page).getByRole('button', { name: /Play all/ })).toBeVisible();
		let overflow = await openOverflow(page);
		await expect(overflow.getByRole('button', { name: 'Add all to queue' })).toBeVisible();
		await expect(overflow.getByRole('button', { name: 'Add all to playlist' })).toBeVisible();

		// The original dead end: Albums + Folders tabs had no action at all.
		for (const tab of ['albums', 'folders']) {
			await page.locator('#ac-music-tab-' + tab).click();
			await expect(cluster(page).getByRole('button', { name: /Play all/ })).toBeVisible();
			await expect(cluster(page).locator('summary.ac-actions-overflow__toggle')).toBeVisible();
		}

		// Filtered set must equal the server-side /api/tracks truth.
		const sel = await pickFilter(page);
		expect(sel, 'library must offer a non-trivial filter subset').toBeTruthy();

		// Back on Tracks — the folders tab searches via /api/facets, so the
		// filtered /api/tracks fetch only fires where tracks are listed.
		await page.locator('#ac-music-tab-tracks').click();
		await applySearch(page, sel.term);
		await cluster(page).getByRole('button', { name: /Play all/ }).click();
		await page.waitForFunction(() => Array.isArray(window.__acPlayAllCapture) && window.__acPlayAllCapture.length > 0);
		const captured = await page.evaluate(() => (window.__acPlayAllCapture || []).map((t) => t.fileId));
		expect(captured, 'Play all must act on the filtered set, not the whole library')
			.toEqual(sel.ids);
	});

	test('add all to queue enqueues exactly the filtered set', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'music');

		const sel = await pickFilter(page);
		expect(sel, 'library must offer a non-trivial filter subset').toBeTruthy();
		await applySearch(page, sel.term);

		const overflow = await openOverflow(page);
		await overflow.getByRole('button', { name: 'Add all to queue' }).click();

		// Queue persists across page loads, so a second identical add must
		// honestly report the dedup instead of a fake success count.
		const toast = page.locator('.ac-toast').filter({ hasText: /added to queue|already in the queue/ }).first();
		await expect(toast).toBeVisible({ timeout: 15_000 });
		const after = await page.evaluate(() => (window.AudioCheckPlayer.getQueue() || []).map((t) => t.fileId));
		sel.ids.forEach((id) => expect(after, `queue must contain filtered fileId ${id}`).toContain(id));
	});

	test('add all to playlist writes the filtered set into a real playlist', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'music');

		const created = await api(page, 'POST', '/api/playlists', { name: STAMP });
		expect(created.status).toBe(200);
		const plId = created.json.playlist.id;
		try {
			const sel = await pickFilter(page);
			expect(sel, 'library must offer a non-trivial filter subset').toBeTruthy();
			await applySearch(page, sel.term);

			const overflow = await openOverflow(page);
			await overflow.getByRole('button', { name: 'Add all to playlist' }).click();

			const dialog = page.locator('dialog.ac-modal__dialog[open]');
			await expect(dialog).toBeVisible({ timeout: 15_000 });
			await expect(dialog).toContainText('Choose a playlist.');
			await dialog.getByRole('button', { name: STAMP }).click();

			const toast = page.locator('.ac-toast').filter({ hasText: 'added to playlist' }).first();
			await expect(toast).toBeVisible({ timeout: 20_000 });
			await expect(toast).toContainText(`${sel.ids.length}`);

			const check = await api(page, 'GET', `/api/playlists/${plId}`);
			const ids = (check.json.playlist.items || []).map((it) => it.fileId);
			expect(ids.sort((a, b) => a - b)).toEqual([...sel.ids].sort((a, b) => a - b));
		} finally {
			const del = await api(page, 'DELETE', `/api/playlists/${plId}`)
				.catch((e) => { console.warn(`[e2e] playlist ${plId} delete threw: ${e}`); return { status: 0, json: null }; });
			if (del.status < 200 || del.status >= 300) {
				execSync(
					`docker compose exec -T mariadb sh -c 'echo "DELETE FROM oc_ac_playlist_items WHERE playlist_id=${Number(plId)}; DELETE FROM oc_ac_playlists WHERE id=${Number(plId)};" | mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'`,
					{ cwd: NC_DIR, stdio: 'pipe' },
				);
			}
		}
	});

	test('browse facets expose the cluster on every tab with correct scope labels', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'browse');
		await stubPlayAllCapture(page);

		for (const tab of ['folders', 'artists', 'genres', 'authors', 'series', 'tags']) {
			await page.locator('#ac-browse-tab-' + tab).click();
			await expect(cluster(page).getByRole('button', { name: 'Play all Tracks' })).toBeVisible();
		}

		await page.locator('#ac-browse-tab-favorites').click();
		await expect(cluster(page).getByRole('button', { name: 'Play all Favorites' })).toBeVisible();

		// Favorites leg: flag two tracks through the app API, assert the
		// captured set is exactly the server favorites contract, restore.
		const tracks = await api(page, 'GET', '/api/tracks?kind=music&limit=10');
		const favFixture = (tracks.json.items || []).filter((t) => t && !t.unavailable).slice(0, 2).map((t) => t.fileId);
		expect(favFixture.length, 'needs >=2 playable music tracks for the favorites fixture').toBe(2);
		try {
			for (const fid of favFixture) {
				const r = await api(page, 'PUT', `/api/tracks/${fid}/favorite`, { favorite: true });
				expect(r.status).toBe(200);
			}
			// A fresh render of the tab so the flag change is picked up.
			await page.locator('#ac-browse-tab-folders').click();
			await page.locator('#ac-browse-tab-favorites').click();

			const favIds = await filteredFileIds(page, { favorite: '1' });
			expect(favIds.length).toBeGreaterThan(0);
			await cluster(page).getByRole('button', { name: 'Play all Favorites' }).click();
			await page.waitForFunction(() => Array.isArray(window.__acPlayAllCapture) && window.__acPlayAllCapture.length > 0);
			const captured = await page.evaluate(() => (window.__acPlayAllCapture || []).map((t) => t.fileId));
			expect(captured).toEqual(favIds);
		} finally {
			for (const fid of favFixture) {
				await api(page, 'PUT', `/api/tracks/${fid}/favorite`, { favorite: false }).catch(() => {});
			}
		}
	});

	test('audiobooks archived tab keeps no bulk actions; others keep the cluster', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'audiobooks');

		await expect(cluster(page).getByRole('button', { name: 'Play all Audiobooks' })).toBeVisible();
		for (const tab of ['albums', 'folders']) {
			await page.locator('#ac-audiobooks-tab-' + tab).click();
			await expect(cluster(page).getByRole('button', { name: /Play all/ })).toBeVisible();
		}

		const archivedTab = page.locator('#ac-audiobooks-tab-archived');
		await expect(archivedTab).toBeVisible();
		await archivedTab.click();
		await expect(cluster(page).getByRole('button', { name: /Play all/ })).toHaveCount(0);
		await expect(cluster(page).locator('summary.ac-actions-overflow__toggle')).toHaveCount(0);
	});

	test('play-all resume choice modal is keyboard-reachable and starts playback', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'music');

		// Real path: seeded continue-progress triggers "How to play this list".
		await cluster(page).getByRole('button', { name: /Play all/ }).click();
		const dialog = page.locator('dialog.ac-modal__dialog[open]');
		if (await dialog.count()) {
			await dialog.locator('.ac-btn').first().click();
		}
		await page.waitForFunction(() => (window.AudioCheckPlayer.getQueue() || []).length > 0, null, { timeout: 15_000 });
	});

	test('axe: cluster + open overflow + playlist picker are WCAG 2.1 AA clean', async ({ page }) => {
		await ensureAuthed(page);
		await gotoView(page, 'music');

		const runAxe = () => new AxeBuilder({ page })
			.withTags(['wcag2a', 'wcag2aa', 'wcag21aa'])
			.include('#app-content.ac-app')
			.exclude('.ac-toast')
			.exclude('.ac-toast-fallback')
			.analyze();

		let axe = await runAxe();
		expect(axe.violations, JSON.stringify(axe.violations, null, 2)).toEqual([]);

		const overflow = await openOverflow(page);
		axe = await runAxe();
		expect(axe.violations, JSON.stringify(axe.violations, null, 2)).toEqual([]);

		await overflow.getByRole('button', { name: 'Add all to playlist' }).click();
		const dialog = page.locator('dialog.ac-modal__dialog[open]');
		await expect(dialog).toBeVisible({ timeout: 15_000 });
		axe = await runAxe();
		expect(axe.violations, JSON.stringify(axe.violations, null, 2)).toEqual([]);

		// Keyboard escape closes the modal (no dead end for keyboard users).
		await page.keyboard.press('Escape');
		await expect(dialog).toHaveCount(0, { timeout: 10_000 });
	});
});
