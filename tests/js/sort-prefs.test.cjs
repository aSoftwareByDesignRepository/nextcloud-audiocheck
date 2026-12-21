#!/usr/bin/env node
/**
 * Behavioural tests for js/common/sort-prefs.js (UX-01 / BE-16).
 *
 * Locks the contract:
 *  - rendered rosters equal the server allowlist (roster-equality)
 *  - pref writes debounce 500 ms and only for pref-allowlisted values
 *  - unknown stored values fall back to title/added (UX-01-AC-4)
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'sort-prefs.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

const puts = [];
const timers = [];
const sandbox = {
	console,
	Number,
	String,
	Array,
	Object,
	Math,
	setTimeout(fn) { timers.push(fn); return timers.length; },
	clearTimeout(id) { if (id > 0 && id <= timers.length) { timers[id - 1] = null; } },
	t: (app, text) => text,
};
sandbox.window = sandbox;
sandbox.AudioCheckApi = {
	put(p, body) {
		puts.push({ path: p, body });
		return Promise.resolve({ prefs: {} });
	},
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox, { filename: 'sort-prefs.js' });

const SP = sandbox.AudioCheckSortPrefs;
assert(!!SP, 'module exports AudioCheckSortPrefs');

/* --- roster equality ---------------------------------------------- */
assert(SP.TRACK_SORT_VALUES.join(',') === 'track,title,artist,added,played',
	'track roster = server allowlist incl. BE-16 track, got ' + SP.TRACK_SORT_VALUES);
assert(SP.COLLECTION_SORT_VALUES.join(',') === 'title,artist,added,played',
	'collection roster = server allowlist, got ' + SP.COLLECTION_SORT_VALUES);
assert(SP.TRACK_PREF_VALUES.indexOf('track') !== -1, 'track in pref allowlist (BE-16)');
assert(SP.COLLECTION_PREF_VALUES.indexOf('track') === -1, 'collections pref allowlist has no track');
assert(SP.trackSortOptions('Author').length === 5, 'five rendered track options');
assert(SP.trackSortOptions('Author').find((o) => o.v === 'track'), 'track option rendered');

/* --- initial sort / fallback --------------------------------------- */
assert(SP.initialTrackSort() === 'title', 'unset pref → title');
assert(SP.initialCollectionSort() === 'added', 'unset pref → added');
sandbox.AudioCheckUserPrefs = { defaultTrackSort: 'bogus', defaultCollectionSort: 'artist' };
assert(SP.initialTrackSort() === 'title', 'corrupt pref → default (AC-4)');
assert(SP.initialCollectionSort() === 'artist', 'valid collection pref honoured');
assert(SP.currentTrackPref() === 'title', 'currentTrackPref fallback');

/* --- persist: debounce + allowlist --------------------------------- */
SP.persistTrackSort('artist');
SP.persistTrackSort('title');
assert(puts.length === 0, 'debounced: nothing sent synchronously');
timers.forEach((fn) => { if (fn) fn(); });
assert(puts.length === 1, 'one write after debounce, got ' + puts.length);
assert(puts[0].body.defaultTrackSort === 'title', 'last value wins: ' + JSON.stringify(puts[0].body));
assert(puts[0].path === '/apps/audiocheck/api/prefs', 'writes to prefs endpoint');

puts.length = 0;
timers.length = 0;
SP.persistTrackSort('played'); // list-sort only, not pref-allowlisted
timers.forEach((fn) => { if (fn) fn(); });
assert(puts.length === 0, 'non-allowlisted value never persisted');

SP.persistCollectionSort('title');
timers.forEach((fn) => { if (fn) fn(); });
assert(puts.length === 1 && puts[0].body.defaultCollectionSort === 'title',
	'collection pref key written: ' + JSON.stringify(puts[0] && puts[0].body));

/* --- debounce interval ---------------------------------------------- */
assert(SP.DEBOUNCE_MS === 500, '500 ms debounce per UX-01-AC-2');

if (failures) {
	process.stderr.write(failures + ' sort-prefs assertions failed\n');
	process.exit(1);
}
process.stdout.write('sort-prefs.test: OK\n');
