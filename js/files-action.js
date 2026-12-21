/**
 * Files open actions for AudioCheck (BE-05).
 *
 * Modern Nextcloud registers file actions by pushing action objects into
 * window._nc_fileactions — the same registry @nextcloud/files'
 * registerFileAction() writes to. The legacy registerAction API of the old
 * Files app is gone; registering there would silently do nothing on NC >= 28.
 *
 * Two actions:
 *  - audiocheck-play-file: single readable audio node (audio/* mimes plus
 *    the m4a/m4b/mp4 audio-container detection for video/mp4 files).
 *  - audiocheck-play-folder: single readable directory node.
 *
 * exec() deep-links into the app (?fileId= / ?folderId=), matching the
 * handler in js/app.js.
 */
(function () {
	'use strict';

	var FILE_ACTION_ID = 'audiocheck-play-file';
	var FOLDER_ACTION_ID = 'audiocheck-play-folder';

	var AUDIO_MIMES = [
		'audio/mpeg',
		'audio/mp4',
		'audio/x-m4a',
		'audio/m4a',
		'audio/m4b',
		'audio/x-m4b',
		'audio/flac',
		'audio/ogg',
		'audio/vorbis',
		'audio/opus',
		'audio/wav',
		'audio/x-wav',
		'audio/aac',
		'audio/aiff',
		'audio/x-aiff',
		'audio/webm',
	];

	/** mp4-family containers that may hold audio-only content. */
	var AUDIO_CONTAINER_EXTENSIONS = ['mp4', 'm4a', 'm4b'];

	function nodeName(node) {
		if (!node) {
			return '';
		}
		var name = String(node.basename || (node.attributes && node.attributes.filename) || '');
		if (name.indexOf('/') === 0) {
			name = name.substring(name.lastIndexOf('/') + 1);
		}
		return name;
	}

	function nodeMime(node) {
		if (!node) {
			return '';
		}
		return String(node.mime || node.mimetype || (node.attributes && node.attributes.mimetype) || '');
	}

	function nodeFileId(node) {
		if (!node) {
			return 0;
		}
		var id = node.fileid || (node.attributes && node.attributes.fileid) || 0;
		id = parseInt(String(id), 10);
		return Number.isFinite(id) && id > 0 ? id : 0;
	}

	function canRead(node) {
		if (!node || typeof node.permissions !== 'number') {
			return true;
		}
		// OC.PERMISSION_READ === 1
		return (node.permissions & 1) !== 0;
	}

	function isFolderNode(node) {
		if (!node) {
			return false;
		}
		return node.type === 'folder' || nodeMime(node) === 'httpd/unix-directory';
	}

	function isAudioContainerFilename(filename) {
		var ext = (String(filename || '').split('.').pop() || '').toLowerCase();
		return AUDIO_CONTAINER_EXTENSIONS.indexOf(ext) !== -1;
	}

	function isAudioNode(node) {
		var mime = nodeMime(node);
		if (AUDIO_MIMES.indexOf(mime) !== -1) {
			return true;
		}
		// video/mp4 files named *.m4a/*.m4b/*.mp4 are audio containers.
		if (mime === 'video/mp4' && isAudioContainerFilename(nodeName(node))) {
			return true;
		}
		// Generic container mimes still get the action for known audio
		// container extensions (m4a/m4b are often reported this way).
		if ((mime === 'application/octet-stream' || mime === '') && isAudioContainerFilename(nodeName(node))) {
			return true;
		}
		return false;
	}

	function appUrl(query) {
		var base = window.OC && window.OC.generateUrl
			? window.OC.generateUrl('/apps/audiocheck/')
			: '/apps/audiocheck/';
		return base + '?' + query;
	}

	function openNode(node, param) {
		var fileId = nodeFileId(node);
		if (!fileId) {
			return Promise.resolve(false);
		}
		window.location.href = appUrl(param + '=' + encodeURIComponent(fileId));
		return Promise.resolve(null);
	}

	function t_(text) {
		return window.t ? window.t('audiocheck', text) : text;
	}

	function iconSvg() {
		// Headphones glyph (inline clone of img/app.svg, currentColor).
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
			+ '<path fill="none" stroke="currentColor" stroke-width="2.15" stroke-linecap="round" d="M8.25 15.25a7.75 7.75 0 0 1 15.5 0"/>'
			+ '<rect x="6.5" y="15.5" width="4.25" height="9.75" rx="2.125" fill="currentColor"/>'
			+ '<rect x="21.25" y="15.5" width="4.25" height="9.75" rx="2.125" fill="currentColor"/>'
			+ '<rect x="13.875" y="10.25" width="4.25" height="15" rx="2.125" fill="currentColor"/>'
			+ '<path fill="none" stroke="currentColor" stroke-width="2.65" stroke-linecap="round" stroke-linejoin="round" d="M20.35 9.65 23.85 13.15 28.85 6.35"/>'
			+ '</svg>';
	}

	function makeAction(id, order, labelFn, isEnabled, param) {
		return {
			id: id,
			displayName: labelFn,
			iconSvgInline: iconSvg,
			order: order,
			enabled: function (nodes) {
				return Array.isArray(nodes) && nodes.length === 1 && canRead(nodes[0]) && isEnabled(nodes[0]);
			},
			exec: function (node) {
				return openNode(node, param);
			},
			execBatch: function (nodes) {
				if (!Array.isArray(nodes) || nodes.length === 0) {
					return Promise.resolve([]);
				}
				return this.exec(nodes[0]).then(function () {
					return nodes.map(function () { return null; });
				});
			},
		};
	}

	var actions = [
		makeAction(
			FILE_ACTION_ID,
			-50,
			function () { return t_('Play in AudioCheck'); },
			isAudioNode,
			'fileId',
		),
		makeAction(
			FOLDER_ACTION_ID,
			-49,
			function () { return t_('Play folder as album'); },
			isFolderNode,
			'folderId',
		),
	];

	function register() {
		if (!Array.isArray(window._nc_fileactions)) {
			window._nc_fileactions = [];
		}
		actions.forEach(function (action) {
			var exists = window._nc_fileactions.some(function (a) {
				return a && a.id === action.id;
			});
			if (!exists) {
				window._nc_fileactions.push(action);
			}
		});
	}

	if (typeof document !== 'undefined' && document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', register);
	} else {
		register();
	}
})();
