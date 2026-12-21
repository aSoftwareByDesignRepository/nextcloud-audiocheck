/**
 * Default sort preferences (UX-01 / BE-12 / BE-16).
 *
 * Owns the sort roster for track and collection lists — the rendered
 * options MUST equal the server allowlist (roster-equality contract):
 *  - tracks:      track | title | artist | added | played
 *  - collections: title | artist | added | played
 *
 * The pref allowlist is narrower than the query allowlist (SPEC §24 UX-01
 * `title | added | artist` plus `track` for tracks per BE-16): a one-off
 * sort like `played` applies to the list but is never persisted — a
 * non-allowlisted write would 400 and confuse the "Default" badge.
 *
 * Writes are debounced 500 ms per UX-01-AC-2; failures are silent per the
 * spec failure modes ("keep the local value and retry on next change").
 */
(function () {
	'use strict';

	var DEBOUNCE_MS = 500;

	/** Query-allowlist rosters — equal to LibraryService SORT_* values. */
	var TRACK_SORT_VALUES = ['track', 'title', 'artist', 'added', 'played'];
	var COLLECTION_SORT_VALUES = ['title', 'artist', 'added', 'played'];

	/** Values the prefs endpoint accepts (UX-01 + BE-16 'track' for tracks). */
	var TRACK_PREF_VALUES = ['title', 'artist', 'added', 'track'];
	var COLLECTION_PREF_VALUES = ['title', 'artist', 'added'];

	var TRACK_DEFAULT = 'title';
	var COLLECTION_DEFAULT = 'added';

	var timers = { tracks: null, collections: null };

	function prefs() {
		return window.AudioCheckUserPrefs || {};
	}

	function isPrefAllowed(kind, value) {
		var roster = kind === 'collections' ? COLLECTION_PREF_VALUES : TRACK_PREF_VALUES;
		return roster.indexOf(value) !== -1;
	}

	function currentTrackPref() {
		var v = prefs().defaultTrackSort;
		return isPrefAllowed('tracks', v) ? v : TRACK_DEFAULT;
	}

	function currentCollectionPref() {
		var v = prefs().defaultCollectionSort;
		return isPrefAllowed('collections', v) ? v : COLLECTION_DEFAULT;
	}

	function sortLabelFor(value, artistLabel) {
		switch (value) {
			case 'track': return t('audiocheck', 'Book order');
			case 'title': return t('audiocheck', 'Title');
			case 'artist': return artistLabel || t('audiocheck', 'Artist');
			case 'added': return t('audiocheck', 'Recently added');
			case 'played': return t('audiocheck', 'Recently played');
			default: return value;
		}
	}

	function optionsFor(values, artistLabel) {
		return values.map(function (v) {
			return { v: v, l: sortLabelFor(v, artistLabel) };
		});
	}

	function persist(kind, value) {
		if (!isPrefAllowed(kind, value)) {
			// One-off sort only — not silently permanent (UXL-10).
			return;
		}
		if (typeof AudioCheckApi === 'undefined' || !AudioCheckApi || typeof AudioCheckApi.put !== 'function') {
			return;
		}
		window.clearTimeout(timers[kind]);
		var key = kind === 'collections' ? 'defaultCollectionSort' : 'defaultTrackSort';
		var body = {};
		body[key] = value;
		// Optimistic: the badge follows the user's choice immediately; a
		// failed write is retried on the next change per spec.
		window.AudioCheckUserPrefs = Object.assign({}, prefs(), body);
		timers[kind] = window.setTimeout(function () {
			AudioCheckApi.put('/apps/audiocheck/api/prefs', body)
				.then(function (r) {
					if (r && r.prefs) {
						window.AudioCheckUserPrefs = r.prefs;
					}
				})
				.catch(function () { /* prefs writes are best-effort (spec) */ });
		}, DEBOUNCE_MS);
	}

	window.AudioCheckSortPrefs = {
		DEBOUNCE_MS: DEBOUNCE_MS,
		TRACK_SORT_VALUES: TRACK_SORT_VALUES,
		COLLECTION_SORT_VALUES: COLLECTION_SORT_VALUES,
		TRACK_PREF_VALUES: TRACK_PREF_VALUES,
		COLLECTION_PREF_VALUES: COLLECTION_PREF_VALUES,
		TRACK_DEFAULT: TRACK_DEFAULT,
		COLLECTION_DEFAULT: COLLECTION_DEFAULT,

		isPrefAllowed: isPrefAllowed,
		currentTrackPref: currentTrackPref,
		currentCollectionPref: currentCollectionPref,

		initialTrackSort: function () { return currentTrackPref(); },
		initialCollectionSort: function () { return currentCollectionPref(); },

		trackSortOptions: function (artistLabel) {
			return optionsFor(TRACK_SORT_VALUES, artistLabel);
		},
		collectionSortOptions: function (artistLabel) {
			return optionsFor(COLLECTION_SORT_VALUES, artistLabel);
		},
		trackPrefOptions: function (artistLabel) {
			return optionsFor(TRACK_PREF_VALUES, artistLabel);
		},
		collectionPrefOptions: function (artistLabel) {
			return optionsFor(COLLECTION_PREF_VALUES, artistLabel);
		},

		persistTrackSort: function (value) { persist('tracks', value); },
		persistCollectionSort: function (value) { persist('collections', value); },
	};
})();
