/**
 * Bookmark list + actions for server tracks (UX-03 / BE-12 / BE-15).
 *
 * Server contract:
 *  - GET    /api/bookmarks?fileId=<n>   → { bookmarks: rows } (or rows)
 *  - POST   /api/bookmarks              { clientUuid, fileId, positionMs, note }
 *  - PUT    /api/bookmarks/{id}         { positionMs?, note? }
 *  - DELETE /api/bookmarks/{id}
 *
 * clientUuid gives idempotent upsert on (user_id, client_uuid) — retry
 * never duplicates (UX-03-AC-9). Notes are rendered via textContent only
 * (XSS); over-length notes are rejected visibly, never silently stored.
 */
(function () {
	'use strict';

	const C = () => window.AudioCheckComponents;
	const NOTE_MAX = 1000;

	function uuid() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		return 'bm-'
			+ Date.now().toString(36)
			+ '-'
			+ Math.random().toString(36).slice(2, 12);
	}

	function rowList(payload) {
		if (Array.isArray(payload)) return payload;
		return (payload && (payload.bookmarks || payload.items)) || [];
	}

	/**
	 * Pure payload builder (contract-tested).
	 * @returns {object|null} POST body, or null when the input is invalid.
	 */
	function buildCreateBody(input) {
		const fileId = input && (AudioCheckApi && typeof AudioCheckApi.validFileId === 'function'
			? AudioCheckApi.validFileId(input.fileId)
			: parseInt(String(input && input.fileId), 10));
		if (!Number.isFinite(fileId) || fileId <= 0) return null;
		const positionMs = Math.max(0, Math.floor(Number(input.positionMs) || 0));
		const note = String(input.note == null ? '' : input.note).trim();
		if (note.length > NOTE_MAX) return null;
		return {
			clientUuid: input.clientUuid || uuid(),
			fileId,
			positionMs,
			note,
		};
	}

	/**
	 * Pure payload builder for PUT /api/bookmarks/{id} (contract-tested).
	 * Only defined fields are sent; returns null when nothing changes.
	 */
	function buildUpdateBody(input) {
		const body = {};
		if (input && input.positionMs !== undefined) {
			body.positionMs = Math.max(0, Math.floor(Number(input.positionMs) || 0));
		}
		if (input && input.note !== undefined) {
			const note = String(input.note == null ? '' : input.note).trim();
			if (note.length > NOTE_MAX) return null;
			body.note = note;
		}
		return Object.keys(body).length ? body : null;
	}

	function currentPositionMs() {
		const a = document.getElementById('ac-audio');
		return a ? Math.floor(a.currentTime * 1000) : 0;
	}

	function isCurrentTrack(fileId) {
		const track = window.AudioCheckPlayer && AudioCheckPlayer.getCurrentTrack
			? AudioCheckPlayer.getCurrentTrack()
			: null;
		return !!(track && Number(track.fileId) === Number(fileId));
	}

	/** One-tap add at the current playback position (UXL-5). */
	async function addAtCurrentPosition(fileId, onAdded) {
		const body = buildCreateBody({
			fileId,
			positionMs: currentPositionMs(),
			note: '',
		});
		if (!body) {
			AudioCheckMessaging.toast(t('audiocheck', 'Bookmark could not be saved.'), 'error');
			return null;
		}
		const data = await AudioCheckApi.post('/apps/audiocheck/api/bookmarks', body);
		AudioCheckMessaging.toast(t('audiocheck', 'Bookmark added.'));
		if (typeof onAdded === 'function') onAdded(rowList(data)[0] || data.bookmark || null);
		notifyChanged(body.fileId);
		return data;
	}

	/** Cross-surface sync: the now-playing action + the mounted list. */
	function notifyChanged(fileId) {
		try {
			document.dispatchEvent(new CustomEvent('audiocheck-bookmarks-changed', {
				detail: { fileId: Number(fileId) || 0 },
			}));
		} catch (_) { /* older webviews */ }
	}

	/** Edit-note dialog with live counter + visible >1000 rejection (AC-3). */
	function openNoteDialog(bookmark, onSaved) {
		C().openModal({
			title: t('audiocheck', 'Edit bookmark note'),
			primaryLabel: t('audiocheck', 'Save note'),
			render() {
				const el = C().el;
				const wrap = el('div', { className: 'ac-form-row ac-bookmark-note' });
				const area = el('textarea', {
					id: 'ac-bookmark-note-input',
					className: 'ac-input ac-bookmark-note__input',
					attrs: {
						rows: '4',
						'aria-label': t('audiocheck', 'Bookmark note'),
						'aria-describedby': 'ac-bookmark-note-count ac-bookmark-note-error',
					},
					text: bookmark.note || '',
				});
				area.value = bookmark.note || '';
				const counter = el('p', {
					id: 'ac-bookmark-note-count',
					className: 'ac-field__hint',
					attrs: { role: 'status', 'aria-live': 'polite' },
				});
				const fieldError = el('p', {
					id: 'ac-bookmark-note-error',
					className: 'ac-field-error',
					attrs: { role: 'alert', hidden: true },
				});
				function paintCount() {
					const len = area.value.length;
					counter.textContent = t('audiocheck', '{count} / {max} characters', {
						count: String(len),
						max: String(NOTE_MAX),
					});
					const tooLong = len > NOTE_MAX;
					area.setAttribute('aria-invalid', tooLong ? 'true' : 'false');
					fieldError.hidden = !tooLong;
					fieldError.textContent = tooLong
						? t('audiocheck', 'Notes are limited to {max} characters.', { max: String(NOTE_MAX) })
						: '';
				}
				area.addEventListener('input', paintCount);
				paintCount();
				wrap.appendChild(area);
				wrap.appendChild(counter);
				wrap.appendChild(fieldError);
				setTimeout(() => area.focus(), 50);
				return wrap;
			},
			onSubmit: async ({ body }) => {
				const area = body.querySelector('#ac-bookmark-note-input');
				const note = area ? area.value : '';
				const payload = buildUpdateBody({ note });
				if (payload === null) {
					const fieldError = body.querySelector('#ac-bookmark-note-error');
					if (area) area.setAttribute('aria-invalid', 'true');
					if (fieldError) {
						fieldError.hidden = false;
						fieldError.textContent = t('audiocheck', 'Notes are limited to {max} characters.', { max: String(NOTE_MAX) });
					}
					if (area) area.focus();
					return false;
				}
				await AudioCheckApi.put(
					'/apps/audiocheck/api/bookmarks/{id}',
					payload,
					{ params: { id: bookmark.id } },
				);
				AudioCheckMessaging.toast(t('audiocheck', 'Note saved.'));
				if (typeof onSaved === 'function') onSaved();
				return true;
			},
		});
	}

	function jumpToPosition(positionMs) {
		if (window.AudioCheckPlayer && typeof AudioCheckPlayer.seekToMs === 'function') {
			AudioCheckPlayer.seekToMs(Math.max(0, Math.floor(Number(positionMs) || 0)));
		}
	}

	function bookmarkRow(bm, onChanged) {
		const el = C().el;
		const li = el('li', { className: 'ac-bookmark-row' });
		const jumpBtn = el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--compact ac-bookmark-row__jump',
			text: AudioCheckTime ? AudioCheckTime.formatMs(bm.positionMs || 0) : String(bm.positionMs || 0),
			attrs: {
				'aria-label': t('audiocheck', 'Jump to {position}', {
					position: AudioCheckTime ? AudioCheckTime.formatMs(bm.positionMs || 0) : String(bm.positionMs || 0),
				}),
			},
			onClick: () => {
				if (isCurrentTrack(bm.fileId)) {
					jumpToPosition(bm.positionMs);
				} else {
					// Bookmark for another server track: load and play at position.
					AudioCheckApi.get('/apps/audiocheck/api/playable/{fileId}', null, { params: { fileId: bm.fileId } })
						.then((r) => {
							AudioCheckPlayer.playQueue([r.track], 0, Math.max(0, Math.floor(Number(bm.positionMs) || 0)));
							AudioCheckRouter.navigate('now-playing', {}, true);
						})
						.catch((e) => AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error'));
				}
			},
		});
		li.appendChild(jumpBtn);
		const meta = el('div', { className: 'ac-bookmark-row__meta' });
		if (bm.note) {
			/* textContent only — user content, never HTML (XSS contract). */
			meta.appendChild(el('span', { className: 'ac-bookmark-row__note', text: bm.note }));
		} else {
			meta.appendChild(el('span', {
				className: 'ac-bookmark-row__note ac-bookmark-row__note--empty',
				text: t('audiocheck', 'No note'),
			}));
		}
		if (bm.createdAt) {
			const at = Number(bm.createdAt);
			const ms = at > 0 && at < 1e12 ? at * 1000 : at;
			meta.appendChild(el('span', {
				className: 'ac-bookmark-row__time',
				text: new Date(ms).toLocaleString(),
			}));
		}
		li.appendChild(meta);
		const actions = el('div', { className: 'ac-bookmark-row__actions' });
		actions.appendChild(el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--icon',
			attrs: { 'aria-label': t('audiocheck', 'Edit note') },
			text: '✎',
			onClick: () => openNoteDialog(bm, onChanged),
		}));
		actions.appendChild(el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--icon',
			attrs: { 'aria-label': t('audiocheck', 'Delete bookmark') },
			text: '×',
			onClick: () => {
				C().confirmDialog({
					title: t('audiocheck', 'Delete bookmark?'),
					message: t('audiocheck', 'This cannot be undone.'),
					confirmLabel: t('audiocheck', 'Delete bookmark'),
					danger: true,
					onConfirm: async () => {
						await AudioCheckApi.del('/apps/audiocheck/api/bookmarks/{id}', null, { params: { id: bm.id } });
						AudioCheckMessaging.toast(t('audiocheck', 'Bookmark deleted.'));
						onChanged();
					},
				});
			},
		}));
		li.appendChild(actions);
		return li;
	}

	/**
	 * Mount the bookmark section (now-playing / collection detail).
	 * @param {HTMLElement} host
	 * @param {{ fileId: number }} opts
	 */
	function mountSection(host, opts) {
		if (!host) return;
		const fileId = opts && opts.fileId;
		const el = C().el;
		const section = el('section', {
			className: 'ac-now-section ac-now-section--bookmarks ac-bookmarks',
			attrs: { 'aria-labelledby': 'ac-bookmarks-heading', hidden: !fileId },
		});
		if (!fileId) {
			host.appendChild(section);
			return;
		}
		const head = el('div', { className: 'ac-bookmarks__head' });
		head.appendChild(el('h2', {
			id: 'ac-bookmarks-heading',
			className: 'ac-now-section__label',
			text: t('audiocheck', 'Bookmarks'),
		}));
		const addBtn = el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--compact ac-bookmarks__add',
			text: t('audiocheck', 'Add bookmark'),
			attrs: { 'aria-label': t('audiocheck', 'Add bookmark at current position') },
			onClick: async () => {
				addBtn.disabled = true;
				try {
					await addAtCurrentPosition(fileId, () => load());
				} catch (e) {
					AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
				} finally {
					addBtn.disabled = false;
				}
			},
		});
		head.appendChild(addBtn);
		section.appendChild(head);
		const statusEl = el('p', {
			className: 'ac-field__hint ac-bookmarks__status',
			attrs: { role: 'status', 'aria-live': 'polite' },
		});
		section.appendChild(statusEl);
		const listHost = el('div', { className: 'ac-bookmarks__list-host' });
		section.appendChild(listHost);

		function load() {
			if (!section.isConnected) return;
			statusEl.textContent = t('audiocheck', 'Loading…');
			AudioCheckApi.get('/apps/audiocheck/api/bookmarks', { fileId }).then((data) => {
				if (!section.isConnected) return;
				const rows = rowList(data);
				listHost.replaceChildren();
				if (!rows.length) {
					statusEl.textContent = '';
					listHost.appendChild(C().emptyState(
						t('audiocheck', 'No bookmarks yet'),
						t('audiocheck', 'Press “Add bookmark” while listening to mark a moment in this track.'),
						{ icon: 'audiobook', variant: 'section' },
					));
					return;
				}
				const list = el('ul', { className: 'ac-bookmark-list' });
				rows.forEach((bm) => list.appendChild(bookmarkRow(bm, load)));
				listHost.appendChild(list);
				statusEl.textContent = rows.length === 1
					? t('audiocheck', '1 bookmark')
					: t('audiocheck', '{count} bookmarks', { count: String(rows.length) });
			}).catch((e) => {
				if (!section.isConnected) return;
				listHost.replaceChildren();
				listHost.appendChild(C().loadErrorState(
					t('audiocheck', 'Could not load bookmarks'),
					(e && e.message) || t('audiocheck', 'Request failed.'),
					load,
					{ variant: 'section' },
				));
				statusEl.textContent = '';
			});
		}
		const onExternalChange = (ev) => {
			if (ev.detail && Number(ev.detail.fileId) === Number(fileId)) load();
		};
		document.addEventListener('audiocheck-bookmarks-changed', onExternalChange);
		const mo = new MutationObserver(() => {
			if (!section.isConnected) {
				document.removeEventListener('audiocheck-bookmarks-changed', onExternalChange);
				mo.disconnect();
			}
		});
		setTimeout(() => {
			if (section.isConnected) mo.observe(document.body, { childList: true, subtree: true });
		}, 0);
		load();
		host.appendChild(section);
		return section;
	}

	window.AudioCheckBookmarksUi = {
		NOTE_MAX,
		uuid,
		buildCreateBody,
		buildUpdateBody,
		addAtCurrentPosition,
		openNoteDialog,
		mountSection,
	};
})();
