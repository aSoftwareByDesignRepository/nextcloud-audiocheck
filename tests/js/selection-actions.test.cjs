#!/usr/bin/env node
/**
 * Behavioural tests for audiocheck js/common/selection-actions.js.
 *
 * Locks the filtered-selection contract:
 *  - fetchMatchingTracks pages /api/tracks until the filtered set is complete,
 *    drops unavailable rows, and caps at MAX_TRACKS with an honest capped flag
 *  - fetchMatchingFileIds returns the server-side id set capped at MAX_TRACKS
 *  - buildButtons renders one primary Play all plus queue/playlist overflow
 *    actions that read params lazily (live filter at click time)
 *  - empty selections toast "Nothing here yet" instead of starting playback;
 *    capped sets announce the cap before acting
 *
 * Run: node --test tests/js/selection-actions.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'selection-actions.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

function interpolate(key, vars) {
	return String(key).replace(/\{(\w+)\}/g, (m, name) => (vars && vars[name] !== undefined ? vars[name] : m));
}

function makeEl(tag) {
	const el = {
		tagName: String(tag).toUpperCase(),
		children: [],
		attrs: {},
		dataset: {},
		className: '',
		textContent: '',
		disabled: false,
		_listeners: {},
		appendChild(child) { el.children.push(child); return child; },
		setAttribute(k, v) { el.attrs[k] = String(v); },
		getAttribute(k) { return el.attrs[k] !== undefined ? el.attrs[k] : null; },
		addEventListener(ev, fn) { el._listeners[ev] = fn; },
		click() { return el._listeners.click ? el._listeners.click({ preventDefault() {} }) : undefined; },
	};
	return el;
}

/**
 * @param {object} opts
 * @param {(url:string, params:object) => Promise<*>} opts.apiGet — canned API
 */
function boot(opts) {
	const toasts = [];
	const calls = { playQueue: [], navigate: [], playAllWithStartChoice: [], openAddToPlaylist: [], apiGet: [] };
	const sandbox = {
		document: { createElement: makeEl },
		t: (app, key, vars) => interpolate(key, vars),
		AudioCheckComponents: {
			el(tag, options) {
				const el = makeEl(tag);
				const o = options || {};
				if (o.className) el.className = o.className;
				if (o.text !== undefined) el.textContent = o.text;
				if (o.attrs) Object.assign(el.attrs, o.attrs);
				if (o.onClick) el._listeners.click = o.onClick;
				return el;
			},
			// mirrors AudioCheckComponents.plural's fallback (no window.n in the sandbox)
			plural(singular, plural, count) {
				const c = Number.isFinite(Number(count)) ? Number(count) : 0;
				return String(c === 1 ? singular : plural).replace('%n', String(c));
			},
		},
		AudioCheckApi: {
			get(url, params) {
				calls.apiGet.push({ url, params });
				return opts.apiGet(url, params);
			},
		},
		AudioCheckMessaging: { toast: (text, kind) => toasts.push({ text, kind }) },
		AudioCheckPlayer: {
			enqueueAll: (tracks) => (opts.enqueueResult !== undefined ? opts.enqueueResult : tracks.length),
			playQueue: (tracks, idx) => calls.playQueue.push({ tracks, idx }),
		},
		AudioCheckRouter: { navigate: (view, params, replace) => calls.navigate.push({ view, params, replace }) },
		AudioCheckPlaybackStart: {
			playAllWithStartChoice: (tracks) => { calls.playAllWithStartChoice.push(tracks); return Promise.resolve(); },
		},
		AudioCheckPlaylistActions: {
			openAddToPlaylist: (ids) => calls.openAddToPlaylist.push(ids),
		},
	};
	sandbox.window = sandbox;
	vm.runInNewContext(SRC, sandbox, { filename: 'selection-actions.js' });
	return { SA: sandbox.AudioCheckSelectionActions, toasts, calls, sandbox };
}

async function main() {
	// --- fetchMatchingTracks: pages, filters unavailable, caps ---
	// The server always returns `limit` rows except on the final page.
	const seenPages = [];
	const a = boot({
		apiGet: async (url, params) => {
			seenPages.push(params.page);
			if (params.page === 1) {
				return {
					items: Array.from({ length: params.limit }, (_, i) => (
						i === 49 ? { fileId: i + 1, unavailable: true } : { fileId: i + 1 }
					)),
					total: params.limit + 5,
				};
			}
			return { items: [{ fileId: 101 }, { fileId: 102 }, { fileId: 103 }], total: params.limit + 5 };
		},
	});
	const res = await a.SA.fetchMatchingTracks({ kind: 'music', q: 'x', sort: 'title' });
	assert(seenPages.join(',') === '1,2', 'pages through /api/tracks until total reached, got ' + seenPages.join(','));
	assert(res.tracks.length === 102, 'unavailable rows dropped (102 playable of 105), got ' + res.tracks.length);
	assert(res.tracks.every((tr) => !tr.unavailable), 'no unavailable track in result');
	assert(res.total === 105 && res.capped === false, 'uncapped result reports server total');
	const qParams = a.calls.apiGet[0].params;
	assert(qParams.kind === 'music' && qParams.q === 'x' && qParams.limit === a.SA.PAGE_SIZE,
		'base params forwarded with paging limit');

	// Cap: server advertises 600, only MAX_TRACKS are collected.
	const capped = boot({
		apiGet: async (url, params) => ({
			items: Array.from({ length: params.limit }, () => ({ fileId: 1 })),
			total: 600,
		}),
	});
	const capRes = await capped.SA.fetchMatchingTracks({});
	assert(capRes.tracks.length === capped.SA.MAX_TRACKS, 'cap stops at MAX_TRACKS');
	assert(capRes.capped === true && capRes.total === 600, 'capped flag + true total exposed');

	// --- fetchMatchingFileIds ---
	const ids = boot({
		apiGet: async () => ({ fileIds: Array.from({ length: 900 }, (_, i) => i + 1), total: 900 }),
	});
	const idRes = await ids.SA.fetchMatchingFileIds({ q: 'x' });
	assert(idRes.fileIds.length === ids.SA.MAX_TRACKS, 'fileIds capped at MAX_TRACKS');
	assert(idRes.capped === true && idRes.total === 900, 'ids result reports cap + total');
	assert(ids.calls.apiGet[0].url === '/apps/audiocheck/api/tracks/ids', 'hits /api/tracks/ids');

	// --- buildButtons shape ---
	const shape = boot({ apiGet: async () => ({ items: [], total: 0 }) });
	const btns = shape.SA.buildButtons({ getParams: () => ({ kind: 'music' }), kindLabel: 'Music' });
	assert(btns.primary.length === 1 && btns.primary[0].textContent === 'Play all', 'primary is Play all');
	assert(btns.primary[0].className.includes('ac-btn--primary'), 'Play all keeps primary style');
	assert(btns.secondary.length === 2, 'two overflow actions');
	assert(btns.secondary[0].textContent === 'Add all to queue', 'overflow: Add all to queue');
	assert(btns.secondary[1].textContent === 'Add all to playlist', 'overflow: Add all to playlist');
	assert(btns.primary[0].getAttribute('aria-label') === 'Play all Music', 'aria-label names the scope');
	assert(typeof btns.syncLabels === 'function', 'syncLabels exported for tab switches');

	// Dynamic kindLabel (facet page swaps Favorites/Tracks per tab).
	let kind = 'Favorites';
	const dyn = boot({ apiGet: async () => ({ items: [], total: 0 }) });
	const dynBtns = dyn.SA.buildButtons({ getParams: () => ({}), kindLabel: () => kind });
	assert(dynBtns.primary[0].getAttribute('aria-label') === 'Play all Favorites', 'dynamic label: Favorites');
	kind = 'Tracks';
	dynBtns.syncLabels();
	assert(dynBtns.primary[0].getAttribute('aria-label') === 'Play all Tracks', 'syncLabels follows tab');

	// --- Play: empty selection warns, never plays ---
	const empty = boot({ apiGet: async () => ({ items: [], total: 0 }) });
	const ebtns = empty.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Music' });
	await ebtns.primary[0].click();
	assert(empty.toasts.some((tst) => tst.text === 'Nothing here yet' && tst.kind === 'warning'),
		'empty selection warns instead of playing');
	assert(empty.calls.playAllWithStartChoice.length === 0 && empty.calls.playQueue.length === 0,
		'no playback started for empty selection');
	assert(ebtns.primary[0].disabled === false, 'button re-enabled after run');

	// --- Play: happy path routes through PlaybackStart with the full set ---
	const happy = boot({
		apiGet: async () => ({ items: [{ fileId: 7 }, { fileId: 8 }], total: 2 }),
	});
	const hbtns = happy.SA.buildButtons({ getParams: () => ({ kind: 'audiobook' }), kindLabel: 'Audiobooks' });
	await hbtns.primary[0].click();
	assert(happy.calls.playAllWithStartChoice.length === 1, 'playAllWithStartChoice invoked');
	assert(happy.calls.playAllWithStartChoice[0].length === 2, 'all matching tracks handed to playback');

	// --- Queue: enqueueAll + honest toast ---
	const queued = boot({
		apiGet: async () => ({ items: [{ fileId: 1 }, { fileId: 2 }, { fileId: 3 }], total: 3 }),
		enqueueResult: 3,
	});
	const qbtns = queued.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Music' });
	await qbtns.secondary[0].click();
	assert(queued.toasts.some((tst) => tst.text === '3 tracks added to queue.'),
		'queue toast reports added count');

	// singular goes through the plural helper, not an English ternary
	const one = boot({
		apiGet: async () => ({ items: [{ fileId: 1 }], total: 1 }),
		enqueueResult: 1,
	});
	await one.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Music' }).secondary[0].click();
	assert(one.toasts.some((tst) => tst.text === '1 track added to queue.'),
		'singular queue toast uses singular form');

	const dup = boot({
		apiGet: async () => ({ items: [{ fileId: 1 }], total: 1 }),
		enqueueResult: 0,
	});
	await dup.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Music' }).secondary[0].click();
	assert(dup.toasts.some((tst) => tst.text === 'All tracks are already in the queue.' && tst.kind === 'info'),
		'all-duplicates queue add reports honestly');

	// --- Playlist: fileIds flow to openAddToPlaylist; cap notice first ---
	const pl = boot({
		apiGet: async (url) => ({ fileIds: [11, 22, 33], total: 3 }),
	});
	const pbtns = pl.SA.buildButtons({ getParams: () => ({ tagId: 9 }), kindLabel: 'Tracks' });
	await pbtns.secondary[1].click();
	assert(pl.calls.openAddToPlaylist.length === 1, 'openAddToPlaylist invoked once');
	assert(String(pl.calls.openAddToPlaylist[0]) === '11,22,33', 'full fileId set forwarded');

	const plCap = boot({
		apiGet: async () => ({ fileIds: Array.from({ length: 900 }, (_, i) => i + 1), total: 900 }),
	});
	await plCap.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Tracks' }).secondary[1].click();
	assert(plCap.calls.openAddToPlaylist[0].length === plCap.SA.MAX_TRACKS, 'playlist add capped at MAX_TRACKS');
	assert(plCap.toasts.some((tst) => tst.text === 'Adding the first 500 matching tracks.' && tst.kind === 'info'),
		'cap notice precedes playlist pick');

	const plEmpty = boot({ apiGet: async () => ({ fileIds: [], total: 0 }) });
	await plEmpty.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Tracks' }).secondary[1].click();
	assert(plEmpty.calls.openAddToPlaylist.length === 0, 'empty selection never opens playlist picker');
	assert(plEmpty.toasts.some((tst) => tst.kind === 'warning'), 'empty playlist selection warns');

	// --- Fallback path when PlaybackStart is absent ---
	const noPS = boot({ apiGet: async () => ({ items: [{ fileId: 1 }], total: 1 }) });
	noPS.sandbox.AudioCheckPlaybackStart = undefined;
	const fbtns = noPS.SA.buildButtons({ getParams: () => ({}), kindLabel: 'Music' });
	await fbtns.primary[0].click();
	assert(noPS.calls.playQueue.length === 1 && noPS.calls.playQueue[0].idx === 0, 'fallback playQueue(0)');
	assert(noPS.calls.navigate[0] && noPS.calls.navigate[0].view === 'now-playing', 'fallback navigates to now-playing');

	if (failures > 0) {
		process.stderr.write('\n' + failures + ' failure(s)\n');
		process.exit(1);
	}
	process.stdout.write('selection-actions.test.cjs OK (audiocheck)\n');
}

main().catch((e) => {
	process.stderr.write('FATAL: ' + (e && e.stack || e) + '\n');
	process.exit(1);
});
