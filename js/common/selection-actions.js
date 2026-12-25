(function () {
	'use strict';

	const C = AudioCheckComponents;
	const PAGE_SIZE = 100;
	const MAX_TRACKS = 500;

	/**
	 * Page through /api/tracks until every row matching baseParams is collected
	 * (bounded by MAX_TRACKS — same cap the play-all flows always used).
	 * @returns {Promise<{tracks: object[], total: number, capped: boolean}>}
	 */
	async function fetchMatchingTracks(baseParams) {
		const tracks = [];
		let pageNum = 1;
		let totalTracks = Infinity;
		while (tracks.length < totalTracks && tracks.length < MAX_TRACKS) {
			const data = await AudioCheckApi.get('/apps/audiocheck/api/tracks', {
				...baseParams,
				limit: PAGE_SIZE,
				page: pageNum,
			});
			const batch = data.items || [];
			batch.forEach((tr) => {
				if (tr && !tr.unavailable) tracks.push(tr);
			});
			totalTracks = data.total != null ? data.total : tracks.length;
			if (batch.length < PAGE_SIZE) break;
			pageNum += 1;
		}
		return {
			tracks,
			total: totalTracks === Infinity ? tracks.length : totalTracks,
			capped: tracks.length >= MAX_TRACKS && totalTracks > tracks.length,
		};
	}

	/**
	 * The full file-ID set for a filtered track list in one call — the same
	 * /api/tracks/ids contract the mobile clients use for "all members".
	 * @returns {Promise<{fileIds: number[], total: number, capped: boolean}>}
	 */
	async function fetchMatchingFileIds(baseParams) {
		const data = await AudioCheckApi.get('/apps/audiocheck/api/tracks/ids', baseParams);
		const all = Array.isArray(data.fileIds) ? data.fileIds : [];
		const total = data.total != null ? data.total : all.length;
		return { fileIds: all.slice(0, MAX_TRACKS), total, capped: all.length > MAX_TRACKS };
	}

	function capNotice() {
		AudioCheckMessaging.toast(
			t('audiocheck', 'Adding the first {count} matching tracks.', { count: String(MAX_TRACKS) }),
			'info',
		);
	}

	async function playSelection(getParams, btn) {
		btn.disabled = true;
		try {
			const { tracks, total, capped } = await fetchMatchingTracks(getParams());
			if (!tracks.length) {
				AudioCheckMessaging.toast(t('audiocheck', 'Nothing here yet'), 'warning');
				return;
			}
			if (capped) {
				AudioCheckMessaging.toast(
					t('audiocheck', 'Playing first {count} tracks.', { count: String(tracks.length) }),
					'info',
				);
			}
			if (window.AudioCheckPlaybackStart) {
				await AudioCheckPlaybackStart.playAllWithStartChoice(tracks);
			} else {
				AudioCheckPlayer.playQueue(tracks, 0);
				AudioCheckRouter.navigate('now-playing', {}, true);
			}
		} catch (e) {
			AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
		} finally {
			btn.disabled = false;
		}
	}

	async function queueSelection(getParams, btn) {
		btn.disabled = true;
		try {
			const { tracks, capped } = await fetchMatchingTracks(getParams());
			if (!tracks.length) {
				AudioCheckMessaging.toast(t('audiocheck', 'Nothing here yet'), 'warning');
				return;
			}
			if (capped) capNotice();
			const added = AudioCheckPlayer.enqueueAll(tracks);
			if (added === 0) {
				AudioCheckMessaging.toast(t('audiocheck', 'All tracks are already in the queue.'), 'info');
				return;
			}
			AudioCheckMessaging.toast(C.plural(
				'1 track added to queue.', '%n tracks added to queue.', added,
			));
		} catch (e) {
			AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
		} finally {
			btn.disabled = false;
		}
	}

	async function playlistSelection(getParams, btn) {
		btn.disabled = true;
		try {
			const { fileIds, capped } = await fetchMatchingFileIds(getParams());
			if (!fileIds.length) {
				AudioCheckMessaging.toast(t('audiocheck', 'Nothing here yet'), 'warning');
				return;
			}
			if (capped) capNotice();
			const PA = window.AudioCheckPlaylistActions;
			if (PA && typeof PA.openAddToPlaylist === 'function') {
				PA.openAddToPlaylist(fileIds);
			}
		} catch (e) {
			AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
		} finally {
			btn.disabled = false;
		}
	}

	/**
	 * The filtered-selection action cluster for library browse pages:
	 * one primary "Play all" plus "More actions" overflow entries that act on
	 * the exact same filtered track set (read lazily via getParams at click
	 * time, so search/sort/toggle state is never stale).
	 *
	 * @param {object} opts
	 * @param {() => object} opts.getParams — current /api/tracks filter params
	 * @param {string | () => string} opts.kindLabel — scope word for aria labels
	 *        ("Music", "Audiobooks", "Tracks", "Favorites"); may vary per tab.
	 * @returns {{primary: HTMLElement[], secondary: HTMLElement[], syncLabels: () => void}}
	 */
	function buildButtons(opts) {
		const getParams = opts.getParams;
		const kindLabel = opts.kindLabel;
		const resolveKind = () => (typeof kindLabel === 'function' ? kindLabel() : kindLabel)
			|| t('audiocheck', 'Tracks');

		const playBtn = C.el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--primary',
			text: t('audiocheck', 'Play all'),
			onClick: () => playSelection(getParams, playBtn),
		});
		const queueBtn = C.el('button', {
			type: 'button',
			className: 'ac-btn',
			text: t('audiocheck', 'Add all to queue'),
			onClick: () => queueSelection(getParams, queueBtn),
		});
		const playlistBtn = C.el('button', {
			type: 'button',
			className: 'ac-btn',
			text: t('audiocheck', 'Add all to playlist'),
			onClick: () => playlistSelection(getParams, playlistBtn),
		});

		function syncLabels() {
			playBtn.setAttribute(
				'aria-label',
				t('audiocheck', 'Play all {kind}', { kind: resolveKind() }),
			);
		}
		syncLabels();

		return {
			primary: [playBtn],
			secondary: [queueBtn, playlistBtn],
			syncLabels,
		};
	}

	window.AudioCheckSelectionActions = {
		PAGE_SIZE,
		MAX_TRACKS,
		fetchMatchingTracks,
		fetchMatchingFileIds,
		buildButtons,
	};
})();
