#!/usr/bin/env node
/**
 * Behavioural tests for js/common/bookmarks-ui.js payload builders (UX-03).
 *
 * Locks: buildCreateBody emits {clientUuid, fileId, positionMs, note} —
 * the idempotency key, trimmed note capped at 1000 chars (AC-3), clamped
 * position — and buildUpdateBody only sends defined fields.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'bookmarks-ui.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

const sandbox = {
	console,
	Number,
	String,
	Object,
	Math,
	Date,
	Array,
	t: (app, text) => text,
};
sandbox.window = sandbox;
sandbox.AudioCheckApi = {
	validFileId: (v) => {
		const id = typeof v === 'number' ? v : parseInt(String(v ?? ''), 10);
		return Number.isFinite(id) && id > 0 ? id : null;
	},
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox, { filename: 'bookmarks-ui.js' });

const BU = sandbox.AudioCheckBookmarksUi;
assert(!!BU, 'module exports AudioCheckBookmarksUi');
assert(BU.NOTE_MAX === 1000, 'note cap is 1000');

/* --- buildCreateBody -------------------------------------------------- */
const body = BU.buildCreateBody({ fileId: 42, positionMs: 12345.9, note: '  hello  ' });
assert(body && body.fileId === 42, 'fileId passed through');
assert(body.positionMs === 12345, 'position floored: ' + body.positionMs);
assert(body.note === 'hello', 'note trimmed');
assert(typeof body.clientUuid === 'string' && body.clientUuid.length >= 8,
	'clientUuid generated for idempotency: ' + body.clientUuid);
const keys = Object.keys(body).sort();
assert(keys.join(',') === 'clientUuid,fileId,note,positionMs',
	'body carries exactly the contract fields: ' + keys);
const custom = BU.buildCreateBody({ fileId: '7', positionMs: 0, clientUuid: 'bm-fixed' });
assert(custom.clientUuid === 'bm-fixed', 'caller-supplied clientUuid honoured');
assert(custom.note === '', 'missing note → empty string');
assert(BU.buildCreateBody({ fileId: 0, positionMs: 1, note: '' }) === null, 'fileId 0 rejected');
assert(BU.buildCreateBody({ fileId: -1, positionMs: 1, note: '' }) === null, 'negative fileId rejected');
assert(BU.buildCreateBody({ fileId: 'abc', positionMs: 1, note: '' }) === null, 'non-numeric fileId rejected');
assert(BU.buildCreateBody({ fileId: 1, positionMs: -5, note: '' }).positionMs === 0,
	'negative position clamped to 0');
assert(BU.buildCreateBody({ fileId: 1, positionMs: 0, note: 'x'.repeat(1000) }) !== null,
	'exactly 1000 chars accepted');
assert(BU.buildCreateBody({ fileId: 1, positionMs: 0, note: 'x'.repeat(1001) }) === null,
	'1001 chars rejected — nothing stored (AC-3)');
assert(BU.buildCreateBody({ fileId: 1, positionMs: 0, note: ' ' + 'x'.repeat(999) }) !== null,
	'cap applies to trimmed note');

/* --- buildUpdateBody --------------------------------------------------- */
const upd = BU.buildUpdateBody({ note: '  hi ' });
assert(upd && upd.note === 'hi' && !('positionMs' in upd), 'note-only update: ' + JSON.stringify(upd));
const updPos = BU.buildUpdateBody({ positionMs: 500.7 });
assert(updPos && updPos.positionMs === 500, 'position-only update floored');
assert(BU.buildUpdateBody({}) === null, 'empty update → null');
assert(BU.buildUpdateBody({ note: 'x'.repeat(1001) }) === null, 'overlong note rejected');
assert(BU.buildUpdateBody({ positionMs: -2 }).positionMs === 0, 'position clamped');

if (failures) {
	process.stderr.write(failures + ' bookmarks-ui assertions failed\n');
	process.exit(1);
}
process.stdout.write('bookmarks-payload.test: OK\n');
