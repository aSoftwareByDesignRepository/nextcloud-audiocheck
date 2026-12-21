#!/usr/bin/env node
/**
 * Behavioural test for js/common/archive-ui.js (UX-02-AC-5).
 *
 * Locks the contract: archiving an unfinished book shows the mandated
 * confirmation and cancelling it writes nothing; a finished book archives
 * without a confirmation round-trip.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'archive-ui.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

const posts = [];
const confirmCalls = [];
let confirmResult = true;

function fakeEl() {
	return {
		children: [],
		attrs: {},
		appendChild(c) { this.children.push(c); },
		remove() {},
		addEventListener() {},
		setAttribute(k, v) { this.attrs[k] = v; },
		classList: { add() {}, remove() {}, toggle() {} },
	};
}

const sandbox = {
	console,
	Promise,
	String,
	Object,
	Math,
	JSON,
	setTimeout: (fn) => { fn(); return 0; },
	clearTimeout: () => {},
	document: { getElementById: () => fakeEl(), createElement: () => fakeEl() },
	AudioCheckApi: {
		post(p, body) {
			posts.push({ path: p, body });
			return Promise.resolve({ ok: true });
		},
		get() { return Promise.resolve({ items: [] }); },
	},
	AudioCheckMessaging: { toast() {} },
	AudioCheckRouter: { navigate() {} },
	t: (app, text) => text,
};
sandbox.window = sandbox;
sandbox.window.AudioCheckComponents = {
	confirmDialog(opts) {
		confirmCalls.push(opts);
		return Promise.resolve(confirmResult);
	},
	el: () => fakeEl(),
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox, { filename: 'archive-ui.js' });

const AU = sandbox.AudioCheckArchiveUi;
assert(AU && typeof AU.archive === 'function', 'module exports AudioCheckArchiveUi.archive');

const book = { collectionKey: 'col-1', label: 'Book', kind: 'audiobook', fullyListened: false };

(async () => {
	/* --- cancel path: dialog appears, nothing is written ------------- */
	confirmResult = false;
	const cancelled = await AU.archive(book);
	assert(confirmCalls.length === 1, 'unfinished book shows the confirmation, got ' + confirmCalls.length);
	assert(/not finished/i.test(confirmCalls[0].message), 'message warns the book is unfinished');
	assert(posts.length === 0, 'cancel writes nothing, got ' + posts.length + ' posts');
	assert(cancelled === false, 'cancel resolves false');

	/* --- confirm path: exactly one archive write --------------------- */
	confirmResult = true;
	confirmCalls.length = 0;
	posts.length = 0;
	const confirmed = await AU.archive(book);
	assert(confirmCalls.length === 1, 'confirm shown before write');
	assert(posts.length === 1 && posts[0].path === '/apps/audiocheck/api/archived',
		'exactly one write to /api/archived, got ' + JSON.stringify(posts));
	assert(posts[0].body.collectionKey === 'col-1', 'write carries the collection key verbatim');
	assert(confirmed === true, 'confirm resolves true');

	/* --- finished book: no confirmation needed ----------------------- */
	confirmCalls.length = 0;
	posts.length = 0;
	await AU.archive({ collectionKey: 'col-2', label: 'Done', kind: 'audiobook', fullyListened: true });
	assert(confirmCalls.length === 0, 'finished book skips the confirmation, got ' + confirmCalls.length);
	assert(posts.length === 1, 'finished book writes directly');

	/* --- missing key: no dialog, no write ---------------------------- */
	confirmCalls.length = 0;
	posts.length = 0;
	const noKey = await AU.archive({});
	assert(noKey === false && confirmCalls.length === 0 && posts.length === 0,
		'missing collectionKey is a no-op');

	if (failures === 0) {
		process.stdout.write('archive-confirm.test.cjs: all assertions passed\n');
	} else {
		process.stderr.write(failures + ' assertion(s) failed\n');
		process.exit(1);
	}
})().catch((e) => {
	process.stderr.write('archive-confirm.test.cjs threw: ' + (e && e.stack ? e.stack : e) + '\n');
	process.exit(1);
});
