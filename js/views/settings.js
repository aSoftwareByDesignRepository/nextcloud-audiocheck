(function () {
	'use strict';
	const C = AudioCheckComponents;

	AudioCheckRouter.register('settings', {
		render() {
			const frag = document.createDocumentFragment();
			const body = C.el('div', { className: 'ac-page-body ac-settings-page ac-page-stack' });

			const form = C.el('form', {
				className: 'ac-form',
				attrs: { 'data-ac-autosave': 'prefs', novalidate: 'novalidate' },
			});

			const status = C.el('p', {
				className: 'ac-autosave-status',
				attrs: {
					id: 'ac-prefs-autosave',
					role: 'status',
					'aria-live': 'polite',
					'data-state': 'idle',
				},
				text: t('audiocheck', 'Changes save automatically.'),
			});

			const playbackFs = C.el('fieldset', { className: 'ac-fieldset' });
			playbackFs.appendChild(C.el('legend', { className: 'ac-fieldset__legend', text: t('audiocheck', 'Playback') }));

			const speedRow = C.el('div', { className: 'ac-form-row' });
			speedRow.appendChild(C.el('label', { attrs: { for: 'ac-default-speed' }, text: t('audiocheck', 'Default playback speed') }));
			const speed = C.el('select', { id: 'ac-default-speed', className: 'ac-input', attrs: { 'aria-describedby': 'ac-speed-hint ac-prefs-autosave' } });
			AudioCheckConstants.SPEED_PRESETS.forEach((s) => {
				const o = document.createElement('option');
				o.value = String(s);
				o.textContent = (s / 100).toFixed(2) + '×';
				speed.appendChild(o);
			});
			speedRow.appendChild(speed);
			speedRow.appendChild(C.el('p', {
				id: 'ac-speed-hint',
				className: 'ac-field__hint',
				text: t('audiocheck', 'Used when AudioCheck starts with no saved queue. Changing speed while listening applies to the whole queue.'),
			}));

			const volumeRow = C.el('div', { className: 'ac-form-row' });
			volumeRow.appendChild(C.el('label', { attrs: { for: 'ac-default-volume' }, text: t('audiocheck', 'Default volume') }));
			const volumeWrap = C.el('div', { className: 'ac-settings-volume' });
			const volumeSlider = C.el('input', {
				type: 'range',
				id: 'ac-default-volume',
				className: 'ac-volume__slider',
				attrs: {
					min: '0',
					max: '100',
					value: '100',
					'aria-describedby': 'ac-volume-hint ac-prefs-autosave',
					'aria-valuetext': t('audiocheck', 'Volume {percent}%', { percent: '100' }),
				},
			});
			const volumeValue = C.el('span', { className: 'ac-volume__value', id: 'ac-default-volume-value', text: '100%' });
			volumeWrap.appendChild(volumeSlider);
			volumeWrap.appendChild(volumeValue);
			volumeRow.appendChild(volumeWrap);
			volumeRow.appendChild(C.el('p', {
				id: 'ac-volume-hint',
				className: 'ac-field__hint',
				text: t('audiocheck', 'Applied when you open AudioCheck. You can also change volume in the mini player or Now playing.'),
			}));

			const resumeRow = C.el('div', { className: 'ac-form-row ac-form-row--checkbox' });
			const resume = C.el('input', {
				id: 'ac-resume-on-open',
				type: 'checkbox',
				attrs: { 'aria-describedby': 'ac-resume-hint ac-prefs-autosave' },
			});
			resumeRow.appendChild(resume);
			resumeRow.appendChild(C.el('label', { attrs: { for: 'ac-resume-on-open' }, text: t('audiocheck', 'Resume where you left off') }));
			resumeRow.appendChild(C.el('p', {
				id: 'ac-resume-hint',
				className: 'ac-field__hint',
				text: t('audiocheck', 'When enabled, opening a track continues from your saved position.'),
			}));

			const globalMiniRow = C.el('div', { className: 'ac-form-row ac-form-row--checkbox' });
			const globalMini = C.el('input', {
				id: 'ac-show-global-mini',
				type: 'checkbox',
				attrs: { 'aria-describedby': 'ac-global-mini-hint ac-prefs-autosave' },
			});
			globalMiniRow.appendChild(globalMini);
			globalMiniRow.appendChild(C.el('label', {
				attrs: { for: 'ac-show-global-mini' },
				text: t('audiocheck', 'Show player on other pages'),
			}));
			globalMiniRow.appendChild(C.el('p', {
				id: 'ac-global-mini-hint',
				className: 'ac-field__hint',
				text: t('audiocheck', 'Off by default. When on, a small player stays at the bottom of Files, Photos, and other apps while something is playing. You can still press Close player on the bar to hide it for this session.'),
			}));

			playbackFs.appendChild(speedRow);
			playbackFs.appendChild(volumeRow);
			playbackFs.appendChild(resumeRow);
			playbackFs.appendChild(globalMiniRow);

			/* Default sort (UX-01): selects render exactly the pref
			 * allowlist — the same values the server validates. */
			const sortFs = C.el('fieldset', { className: 'ac-fieldset' });
			sortFs.appendChild(C.el('legend', { className: 'ac-fieldset__legend', text: t('audiocheck', 'Default sorting') }));
			const SP = window.AudioCheckSortPrefs;

			const trackSortRow = C.el('div', { className: 'ac-form-row' });
			trackSortRow.appendChild(C.el('label', { attrs: { for: 'ac-default-track-sort' }, text: t('audiocheck', 'Track lists') }));
			const trackSort = C.el('select', {
				id: 'ac-default-track-sort',
				className: 'ac-input',
				attrs: { 'aria-describedby': 'ac-default-sort-hint ac-prefs-autosave' },
			});
			(SP ? SP.trackPrefOptions() : [
				{ v: 'title', l: t('audiocheck', 'Title') },
				{ v: 'artist', l: t('audiocheck', 'Artist') },
				{ v: 'added', l: t('audiocheck', 'Recently added') },
			]).forEach((opt) => {
				const o = document.createElement('option');
				o.value = opt.v;
				o.textContent = opt.l;
				trackSort.appendChild(o);
			});
			trackSortRow.appendChild(trackSort);

			const collectionSortRow = C.el('div', { className: 'ac-form-row' });
			collectionSortRow.appendChild(C.el('label', { attrs: { for: 'ac-default-collection-sort' }, text: t('audiocheck', 'Book and album lists') }));
			const collectionSort = C.el('select', {
				id: 'ac-default-collection-sort',
				className: 'ac-input',
				attrs: { 'aria-describedby': 'ac-default-sort-hint ac-prefs-autosave' },
			});
			(SP ? SP.collectionPrefOptions() : [
				{ v: 'title', l: t('audiocheck', 'Title') },
				{ v: 'artist', l: t('audiocheck', 'Artist') },
				{ v: 'added', l: t('audiocheck', 'Recently added') },
			]).forEach((opt) => {
				const o = document.createElement('option');
				o.value = opt.v;
				o.textContent = opt.l;
				collectionSort.appendChild(o);
			});
			collectionSortRow.appendChild(collectionSort);

			const sortResetBtn = C.el('button', {
				type: 'button',
				className: 'ac-btn ac-btn--secondary',
				text: t('audiocheck', 'Reset to defaults'),
				onClick: () => {
					trackSort.value = SP ? SP.TRACK_DEFAULT : 'title';
					collectionSort.value = SP ? SP.COLLECTION_DEFAULT : 'added';
					scheduleSave();
				},
			});
			sortFs.appendChild(trackSortRow);
			sortFs.appendChild(collectionSortRow);
			sortFs.appendChild(C.el('p', {
				id: 'ac-default-sort-hint',
				className: 'ac-field__hint',
				text: t('audiocheck', 'Sort chips in Music, Audiobooks and Browse start on this choice. Picking a different chip saves it as the new default.'),
			}));
			sortFs.appendChild(sortResetBtn);

			const listenedFs = C.el('fieldset', { className: 'ac-fieldset' });
			listenedFs.appendChild(C.el('legend', { className: 'ac-fieldset__legend', text: t('audiocheck', 'Mark as listened') }));
			listenedFs.appendChild(C.el('p', {
				className: 'ac-field__hint',
				text: t('audiocheck', 'Automatically mark tracks as listened when you reach this percentage.'),
			}));
			const listenedRow = C.el('div', {
				className: 'ac-form-row ac-listened-threshold',
				attrs: { role: 'radiogroup', 'aria-label': t('audiocheck', 'Listened threshold'), 'aria-describedby': 'ac-prefs-autosave' },
			});
			const listenedOptions = [75, 80, 85, 90, 95, 100];
			const listenedRadios = [];
			listenedOptions.forEach((percent) => {
				const id = 'ac-listened-' + percent;
				const wrap = C.el('div', { className: 'ac-listened-threshold__option' });
				const radio = C.el('input', { id, type: 'radio', name: 'ac-listened-threshold', value: String(percent) });
				listenedRadios.push(radio);
				wrap.appendChild(radio);
				wrap.appendChild(C.el('label', {
					attrs: { for: id },
					text: t('audiocheck', '{percent}% of duration', { percent: String(percent) }),
				}));
				listenedRow.appendChild(wrap);
			});
			listenedFs.appendChild(listenedRow);

			const scanFs = C.el('fieldset', { className: 'ac-fieldset' });
			scanFs.appendChild(C.el('legend', { className: 'ac-fieldset__legend', text: t('audiocheck', 'Library scanning') }));
			const subRow = C.el('div', { className: 'ac-form-row ac-form-row--checkbox' });
			const subfolders = C.el('input', {
				id: 'ac-scan-subfolders',
				type: 'checkbox',
				attrs: { 'aria-describedby': 'ac-prefs-autosave' },
			});
			subRow.appendChild(subfolders);
			subRow.appendChild(C.el('label', { attrs: { for: 'ac-scan-subfolders' }, text: t('audiocheck', 'Scan subfolders') }));
			subRow.appendChild(C.el('p', {
				className: 'ac-field__hint',
				text: t('audiocheck', 'Include audio in every nested folder — for example Author/Book/Chapter. Applies to new library folders and the default folder.'),
			}));
			scanFs.appendChild(subRow);

			form.appendChild(status);
			form.appendChild(playbackFs);
			form.appendChild(sortFs);
			form.appendChild(listenedFs);
			form.appendChild(scanFs);

			function updateVolumeLabel(v) {
				volumeValue.textContent = v + '%';
				volumeSlider.setAttribute('aria-valuetext', t('audiocheck', 'Volume {percent}%', { percent: String(v) }));
			}

			function setStatus(state, message) {
				if (!status.isConnected) return;
				status.setAttribute('data-state', state);
				status.textContent = message;
			}

			let saveTimer = null;
			let saveSeq = 0;
			let hydrated = false;

			function collectPrefs() {
				return {
					defaultSpeed: parseInt(speed.value, 10),
					defaultVolume: parseInt(volumeSlider.value, 10),
					resumeOnOpen: resume.checked,
					showGlobalMiniPlayer: globalMini.checked,
					scanSubfolders: subfolders.checked,
					listenedThresholdPercent: parseInt(
						(listenedRadios.find((r) => r.checked) || listenedRadios[4]).value,
						10,
					),
					defaultTrackSort: trackSort.value,
					defaultCollectionSort: collectionSort.value,
				};
			}

			function persistPrefs() {
				if (!hydrated || !form.isConnected) {
					return;
				}
				const seq = ++saveSeq;
				const payload = collectPrefs();
				setStatus('saving', t('audiocheck', 'Saving…'));
				AudioCheckApi.put('/apps/audiocheck/api/prefs', payload)
					.then((r) => {
						if (seq !== saveSeq || !form.isConnected) {
							return;
						}
						window.AudioCheckUserPrefs = r.prefs || {};
						if (payload.showGlobalMiniPlayer) {
							try {
								sessionStorage.removeItem('audiocheck_global_player_dismissed');
							} catch (_) { /* ignore */ }
						}
						if (!AudioCheckPlayer.getCurrentTrack()) {
							AudioCheckPlayer.setSpeed(payload.defaultSpeed);
						}
						AudioCheckPlayer.setVolumePercent(payload.defaultVolume, { persist: false });
						setStatus('saved', t('audiocheck', 'Saved.'));
						if (window.AudioCheckMessaging && AudioCheckMessaging.announce) {
							AudioCheckMessaging.announce(t('audiocheck', 'Saved.'));
						}
					})
					.catch((err) => {
						if (seq !== saveSeq || !form.isConnected) {
							return;
						}
						const msg = err.message || t('audiocheck', 'Request failed.');
						setStatus('error', msg);
						AudioCheckMessaging.toast(msg, 'error');
					});
			}

			function scheduleSave() {
				if (!hydrated || !form.isConnected) {
					return;
				}
				window.clearTimeout(saveTimer);
				saveTimer = window.setTimeout(persistPrefs, 280);
			}

			volumeSlider.addEventListener('input', () => {
				const v = parseInt(volumeSlider.value, 10);
				updateVolumeLabel(v);
				AudioCheckPlayer.setVolumePercent(v, { persist: false });
				scheduleSave();
			});
			speed.addEventListener('change', scheduleSave);
			resume.addEventListener('change', scheduleSave);
			globalMini.addEventListener('change', scheduleSave);
			subfolders.addEventListener('change', scheduleSave);
			trackSort.addEventListener('change', scheduleSave);
			collectionSort.addEventListener('change', scheduleSave);
			listenedRadios.forEach((radio) => radio.addEventListener('change', scheduleSave));

			form.addEventListener('submit', (e) => {
				e.preventDefault();
				window.clearTimeout(saveTimer);
				persistPrefs();
			});

			AudioCheckApi.get('/apps/audiocheck/api/prefs').then((r) => {
				speed.value = String(typeof r.prefs.defaultSpeed === 'number' ? r.prefs.defaultSpeed : 100);
				resume.checked = r.prefs.resumeOnOpen !== false;
				// Opt-in only — missing/undefined must stay unchecked (default off).
				globalMini.checked = r.prefs.showGlobalMiniPlayer === true;
				subfolders.checked = r.prefs.scanSubfolders !== false;
				const vol = typeof r.prefs.defaultVolume === 'number' ? r.prefs.defaultVolume : AudioCheckPlayer.getVolumePercent();
				volumeSlider.value = String(vol);
				updateVolumeLabel(vol);
				const threshold = typeof r.prefs.listenedThresholdPercent === 'number'
					? r.prefs.listenedThresholdPercent
					: 95;
				listenedRadios.forEach((radio) => {
					radio.checked = parseInt(radio.value, 10) === threshold;
				});
				/* Unknown stored values fall back to the defaults (UX-01-AC-4). */
				const storedTrackSort = String(r.prefs.defaultTrackSort || '');
				const storedCollectionSort = String(r.prefs.defaultCollectionSort || '');
				trackSort.value = SP && SP.isPrefAllowed('tracks', storedTrackSort)
					? storedTrackSort
					: (SP ? SP.TRACK_DEFAULT : 'title');
				collectionSort.value = SP && SP.isPrefAllowed('collections', storedCollectionSort)
					? storedCollectionSort
					: (SP ? SP.COLLECTION_DEFAULT : 'added');
				hydrated = true;
				setStatus('idle', t('audiocheck', 'Changes save automatically.'));
			}).catch((err) => {
				const msg = err.message || t('audiocheck', 'Request failed.');
				body.replaceChildren(C.loadErrorState(
					t('audiocheck', 'Could not load settings'),
					msg,
					() => AudioCheckRouter.navigate('settings', {}, true),
					{ icon: 'settings' },
				));
				AudioCheckMessaging.toast(msg, 'error');
			});

			const helpDetails = C.el('details', { className: 'ac-disclosure' });
			const helpSummary = C.el('summary', {
				className: 'ac-disclosure__summary',
				text: t('audiocheck', 'Playback help and shortcuts'),
			});
			const helpBody = C.el('div', { className: 'ac-disclosure__body' });

			const onScreen = C.el('div', { className: 'ac-controls-ref' });
			onScreen.appendChild(C.el('p', {
				className: 'ac-field__hint ac-controls-ref__intro',
				text: t('audiocheck', 'You can control playback without the keyboard. Look for these controls:'),
			}));
			const refList = C.el('dl', { className: 'ac-controls-ref__list' });
			[
				[t('audiocheck', 'Mini player (bottom bar)'), t('audiocheck', 'Play, pause, previous, next, seek, volume, open Now playing, and Close player to hide the bar.')],
				[t('audiocheck', 'Now playing'), t('audiocheck', 'Full player with cover, seek bar, jump back/forward 30 seconds, shuffle, repeat, speed, volume, queue, and chapters.')],
				[t('audiocheck', 'This page'), t('audiocheck', 'Default speed, volume, and resume preferences.')],
			].forEach(([where, what]) => {
				refList.appendChild(C.el('dt', { text: where }));
				refList.appendChild(C.el('dd', { text: what }));
			});
			onScreen.appendChild(refList);
			onScreen.appendChild(C.el('button', {
				type: 'button',
				className: 'ac-btn ac-btn--secondary',
				text: t('audiocheck', 'Open Now playing'),
				onClick: () => AudioCheckRouter.navigate('now-playing', {}, true),
			}));

			const shortcuts = C.el('div', { className: 'ac-shortcuts' });
			shortcuts.appendChild(C.el('p', {
				className: 'ac-field__hint',
				text: t('audiocheck', 'Shortcuts work when no text field is focused and no dialog is open.'),
			}));
			const dl = C.el('dl', { className: 'ac-shortcuts__list' });
			[
				[t('audiocheck', 'Space or K'), t('audiocheck', 'Play / pause')],
				[t('audiocheck', 'M'), t('audiocheck', 'Mute / unmute')],
				[t('audiocheck', '← / →'), t('audiocheck', 'Seek 30 seconds')],
				[t('audiocheck', 'Shift + ← / →'), t('audiocheck', 'Previous / next track')],
				[t('audiocheck', '↑ / ↓'), t('audiocheck', 'Volume up / down')],
				[t('audiocheck', '[ / ]'), t('audiocheck', 'Slower / faster')],
				[t('audiocheck', 'J / L'), t('audiocheck', 'Previous / next chapter')],
			].forEach(([key, desc]) => {
				dl.appendChild(C.el('dt', { text: key }));
				dl.appendChild(C.el('dd', { text: desc }));
			});
			shortcuts.appendChild(dl);

			helpBody.appendChild(onScreen);
			helpBody.appendChild(shortcuts);
			helpDetails.appendChild(helpSummary);
			helpDetails.appendChild(helpBody);

			const libraryLink = C.el('div', { className: 'ac-settings-library' });
			libraryLink.appendChild(C.el('p', {
				className: 'ac-field__hint',
				text: t('audiocheck', 'Add or remove folders to scan in the Library section.'),
			}));
			libraryLink.appendChild(C.el('button', {
				type: 'button',
				className: 'ac-btn ac-btn--primary',
				text: t('audiocheck', 'Open Library'),
				onClick: () => AudioCheckRouter.navigate('library', {}, true),
			}));

			body.appendChild(C.sectionCard(
				t('audiocheck', 'Your preferences'),
				t('audiocheck', 'Defaults used when you open AudioCheck and start new playback.'),
				form,
			));
			body.appendChild(helpDetails);
			body.appendChild(C.sectionCard(
				t('audiocheck', 'Library folders'),
				t('audiocheck', 'Add or remove folders to scan in the Library section.'),
				libraryLink,
			));
			frag.appendChild(body);
			const teardownRoot = document.getElementById('ac-main-content') || document.body;
			const mo = new MutationObserver(() => {
				if (!form.isConnected) {
					window.clearTimeout(saveTimer);
					mo.disconnect();
				}
			});
			mo.observe(teardownRoot, { childList: true, subtree: true });
			return frag;
		},
	});
})();
