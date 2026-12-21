#!/usr/bin/env node
/**
 * Behavioural tests for js/files-action.js (BE-05).
 *
 * Locks the contract:
 *  - registers exactly two actions on window._nc_fileactions
 *    (audiocheck-play-file / audiocheck-play-folder), idempotently
 *  - enabled() requires exactly one readable node of the right kind
 *  - exec() deep-links ?fileId= / ?folderId= into the app
 *  - zero references to the removed OCA.Files API
 *
 * Run: node tests/js/files-action.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'files-action.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	}
}

function makeSandbox() {
	const sandbox = {
		console,
		Number,
		Array,
		String,
		Promise,
		encodeURIComponent,
		document: {
			readyState: 'complete',
			addEventListener() { throw new Error('unexpected listener'); },
		},
	};
	sandbox.window = sandbox;
	sandbox.OC = { generateUrl: (p) => p };
	sandbox.t = (app, text) => text;
	sandbox.location = { href: '' };
	vm.createContext(sandbox);
	return sandbox;
}

function loadActions() {
	const sandbox = makeSandbox();
	vm.runInContext(SRC, sandbox, { filename: 'files-action.js' });
	return sandbox;
}

/* --- static contract: no legacy API ----------------------------- */
assert(!/OCA\.Files\b/.test(SRC), 'source must not reference OCA.Files');
assert(!/fileActions\.registerAction/.test(SRC), 'source must not call OCA.Files.fileActions.registerAction');
assert(/_nc_fileactions/.test(SRC), 'source must register on window._nc_fileactions');

/* --- registration ------------------------------------------------ */
const s1 = loadActions();
assert(Array.isArray(s1._nc_fileactions), 'registry array created');
assert(s1._nc_fileactions.length === 2, 'two actions registered, got ' + s1._nc_fileactions.length);
const file = s1._nc_fileactions.find((a) => a.id === 'audiocheck-play-file');
const folder = s1._nc_fileactions.find((a) => a.id === 'audiocheck-play-folder');
assert(!!file, 'audiocheck-play-file registered');
assert(!!folder, 'audiocheck-play-folder registered');
assert(typeof file.displayName === 'function' && file.displayName() === 'Play in AudioCheck', 'file displayName');
assert(typeof folder.displayName === 'function' && folder.displayName() === 'Play folder as album', 'folder displayName');
assert(typeof file.iconSvgInline === 'function' && file.iconSvgInline().indexOf('<svg') === 0, 'iconSvgInline returns svg');
assert(typeof file.exec === 'function' && typeof file.execBatch === 'function', 'exec + execBatch present');

/* --- idempotent registration ------------------------------------ */
vm.runInContext(SRC, s1, { filename: 'files-action.js' });
assert(s1._nc_fileactions.length === 2, 'second evaluation must not duplicate actions, got ' + s1._nc_fileactions.length);

/* --- enabled predicates ------------------------------------------ */
const audioNode = { fileid: 42, basename: 'track.m4b', mime: 'audio/mp4', type: 'file', permissions: 1 };
assert(file.enabled([audioNode]) === true, 'audio node enabled');
assert(file.enabled([audioNode, audioNode]) === false, 'two nodes disable single-node action');
assert(file.enabled([]) === false, 'empty selection disabled');
assert(file.enabled([{ fileid: 1, basename: 'clip.mp4', mime: 'video/mp4', permissions: 1 }]) === true, 'video/mp4 .mp4 container enabled');
assert(file.enabled([{ fileid: 1, basename: 'movie.mp4', mime: 'video/mp4', permissions: 1 }]) === true, 'mp4 ext enabled');
assert(file.enabled([{ fileid: 1, basename: 'movie.mov', mime: 'video/mp4', permissions: 1 }]) === false, 'video/mp4 non-audio ext disabled');
assert(file.enabled([{ fileid: 1, basename: 'x.txt', mime: 'text/plain', permissions: 1 }]) === false, 'plain text disabled');
assert(file.enabled([{ fileid: 1, basename: 'a.mp3', mime: 'audio/mpeg', permissions: 0 }]) === false, 'no-READ permission disabled');
assert(file.enabled([{ fileid: 1, basename: 'a.mp3', mime: 'audio/mpeg' }]) === true, 'missing permissions treated readable');
assert(file.enabled([{ fileid: 1, basename: 'dir', mime: 'httpd/unix-directory', type: 'folder', permissions: 1 }]) === false, 'folder not an audio file');

const dirNode = { fileid: 7, basename: 'Audiobooks', mime: 'httpd/unix-directory', type: 'folder', permissions: 1 };
assert(folder.enabled([dirNode]) === true, 'folder node enabled');
assert(folder.enabled([audioNode]) === false, 'audio node not a folder');
assert(folder.enabled([dirNode, dirNode]) === false, 'two folders disabled');
assert(folder.enabled([{ fileid: 1, basename: 'd', mime: 'httpd/unix-directory', permissions: 0 }]) === false, 'unreadable folder disabled');

/* --- exec --------------------------------------------------------- */
(async () => {
	await file.exec(audioNode);
	assert(s1.location.href === '/apps/audiocheck/?fileId=42', 'file exec navigates to ?fileId=, got ' + s1.location.href);
	await folder.exec(dirNode);
	assert(s1.location.href === '/apps/audiocheck/?folderId=7', 'folder exec navigates to ?folderId=, got ' + s1.location.href);
	const r = await file.exec({ basename: 'a.mp3', mime: 'audio/mpeg' });
	assert(r === false, 'exec without fileid resolves false');
	const batch = await file.execBatch([audioNode, audioNode]);
	assert(Array.isArray(batch) && batch.length === 2, 'execBatch maps results');
	const empty = await file.execBatch([]);
	assert(Array.isArray(empty) && empty.length === 0, 'execBatch empty');

	if (failures) {
		process.stderr.write(failures + ' files-action assertions failed\n');
		process.exit(1);
	}
	process.stdout.write('files-action.test: OK\n');
})();
