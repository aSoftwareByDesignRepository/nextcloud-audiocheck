#!/usr/bin/env node
/**
 * Behavioural tests for js/common/share-dialog.js payload builders (IN-05).
 *
 * Locks: buildShareBody emits exactly {shareType, shareWith, permission}
 * per the server contract and rejects everything else; collaboratorItems
 * maps the {users,groups} response to picker entries.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'share-dialog.js'), 'utf8');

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
	Array,
	t: (app, text) => text,
};
sandbox.window = sandbox;
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox, { filename: 'share-dialog.js' });

const SD = sandbox.AudioCheckShareDialog;
assert(!!SD, 'module exports AudioCheckShareDialog');
assert(SD.PERMISSION.READ === 1 && SD.PERMISSION.EDIT === 2 && SD.PERMISSION.OWNER === 3,
	'permission constants READ=1 EDIT=2 OWNER=3');

/* --- buildShareBody ------------------------------------------------- */
const good = SD.buildShareBody({ shareType: 'user', shareWith: 'bob', permission: 1 });
assert(good && good.shareType === 'user' && good.shareWith === 'bob' && good.permission === 1,
	'valid body emitted verbatim: ' + JSON.stringify(good));
const goodEdit = SD.buildShareBody({ shareType: 'group', shareWith: 'devs', permission: 2 });
assert(goodEdit && goodEdit.permission === 2, 'edit permission accepted');
assert(SD.buildShareBody({ shareType: 'team', shareWith: 'x', permission: 1 }) === null,
	'unknown shareType rejected');
assert(SD.buildShareBody({ shareType: 'user', shareWith: '', permission: 1 }) === null,
	'empty shareWith rejected');
assert(SD.buildShareBody({ shareType: 'user', shareWith: '  bob  ', permission: 1 }).shareWith === 'bob',
	'shareWith trimmed');
assert(SD.buildShareBody({ shareType: 'user', shareWith: 'bob', permission: 3 }) === null,
	'permission 3 rejected (owner is implicit)');
assert(SD.buildShareBody({ shareType: 'user', shareWith: 'bob', permission: 0 }) === null,
	'permission 0 rejected');
assert(SD.buildShareBody({ shareType: 'user', shareWith: 'bob', permission: 'edit' }) === null,
	'non-numeric permission rejected');
assert(SD.buildShareBody(null) === null, 'null input rejected');
assert(SD.buildShareBody({ shareType: 'user', shareWith: 'x'.repeat(65), permission: 1 }) === null,
	'overlong shareWith rejected');

/* --- permission helpers -------------------------------------------- */
assert(SD.isSharedPlaylist({ shared: true }) === true, 'shared flag detected');
assert(SD.isSharedPlaylist({}) === false, 'owned not flagged shared');
assert(SD.canManageShares({ id: 1 }) === true, 'owner manages shares');
assert(SD.canManageShares({ shared: true, permission: 2 }) === false, 'edit recipient cannot re-share');
assert(SD.canEditPlaylist({ id: 1 }) === true, 'owner can edit');
assert(SD.canEditPlaylist({ shared: true, permission: 2 }) === true, 'edit recipient can edit');
assert(SD.canEditPlaylist({ shared: true, permission: 1 }) === false, 'read recipient cannot edit');
assert(SD.canEditPlaylist({ shared: true }) === false, 'shared without permission → read-only');

/* --- collaboratorItems ---------------------------------------------- */
const items = SD.collaboratorItems({
	users: [{ label: 'Bob Loblaw', value: { shareType: 'user', shareWith: 'bob' } }],
	groups: [{ label: 'Developers', value: { shareType: 'group', shareWith: 'devs' } }],
});
assert(items.length === 2, 'two collaborator items');
assert(items[0].id === 'user:bob' && items[0].shareType === 'user' && items[0].shareWith === 'bob',
	'user item shape: ' + JSON.stringify(items[0]));
assert(items[1].id === 'group:devs' && items[1].shareType === 'group', 'group item shape');
assert(items[0].displayName === 'Bob Loblaw', 'display label kept');
assert(SD.collaboratorItems({}).length === 0, 'empty payload → empty list');
assert(SD.collaboratorItems({ users: [{ label: 'X', value: {} }] }).length === 0,
	'malformed entries skipped');

if (failures) {
	process.stderr.write(failures + ' share-dialog assertions failed\n');
	process.exit(1);
}
process.stdout.write('share-payload.test: OK\n');
