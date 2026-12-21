/**
 * AudioCheck personal settings (IN-08): intercepts the prefs form, validates
 * the sort selects against their server-rendered allowlist (data-ac-allowed),
 * and PUTs JSON to the existing prefs endpoint with the CSRF token.
 * Disabling continuity also calls the delete-continuity endpoint (IN-01).
 */
(function () {
	'use strict';

	const tr = typeof t === 'function' ? t : (app, text) => text;
	const strings = {
		saved: tr('audiocheck', 'Saved.'),
		saveFailed: tr('audiocheck', 'Could not save your settings. Please try again.'),
		invalidSort: tr('audiocheck', 'Choose a sort order from the list.'),
	};

	function requestToken(form) {
		const input = form.querySelector('input[name="requesttoken"]');
		if (input && input.value) {
			return input.value;
		}
		return (window.OC && OC.requestToken) || '';
	}

	function setStatus(statusEl, message, state) {
		if (!statusEl) {
			return;
		}
		statusEl.textContent = message;
		statusEl.setAttribute('data-state', state);
	}

	function setFieldError(select, message) {
		const errorEl = document.getElementById(select.id + '-error');
		if (message) {
			select.setAttribute('aria-invalid', 'true');
			if (errorEl) {
				errorEl.textContent = message;
				errorEl.hidden = false;
			}
		} else {
			select.removeAttribute('aria-invalid');
			if (errorEl) {
				errorEl.textContent = '';
				errorEl.hidden = true;
			}
		}
	}

	/**
	 * IN-08-AC-3 client half: the allowlist rendered by the server is the only
	 * valid set — anything else is rejected before the request is even sent.
	 */
	function validateSelect(select) {
		const allowed = (select.getAttribute('data-ac-allowed') || '').split(',').filter(Boolean);
		if (allowed.length > 0 && !allowed.includes(select.value)) {
			setFieldError(select, strings.invalidSort);
			return false;
		}
		setFieldError(select, '');
		return true;
	}

	function gatherPayload(form) {
		const checked = (id) => {
			const el = document.getElementById(id);
			return !!(el && el.checked);
		};
		return {
			resumeOnOpen: checked('ac-personal-resume'),
			showGlobalMiniPlayer: checked('ac-personal-mini-player'),
			continuityEnabled: checked('ac-personal-continuity'),
			defaultTrackSort: form.elements.defaultTrackSort ? form.elements.defaultTrackSort.value : undefined,
			defaultCollectionSort: form.elements.defaultCollectionSort ? form.elements.defaultCollectionSort.value : undefined,
		};
	}

	function apiFetch(url, method, token, body) {
		return fetch(url, {
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'requesttoken': token,
				'OCS-APIREQUEST': 'true',
			},
			body: body === undefined ? undefined : JSON.stringify(body),
		});
	}

	function init() {
		const form = document.getElementById('ac-personal-settings-form');
		if (!form) {
			return;
		}
		const status = document.getElementById('ac-personal-status');
		const saveUrl = form.getAttribute('data-ac-prefs-url') || form.getAttribute('action');
		const selects = [
			document.getElementById('ac-personal-track-sort'),
			document.getElementById('ac-personal-collection-sort'),
		].filter(Boolean);
		const continuityRow = form.querySelector('[data-ac-delete-url]');
		const deleteUrl = continuityRow ? continuityRow.getAttribute('data-ac-delete-url') : '';
		const continuityBox = document.getElementById('ac-personal-continuity');
		const hadContinuity = continuityBox ? continuityBox.checked : false;

		selects.forEach((select) => {
			select.addEventListener('change', () => validateSelect(select));
		});

		form.addEventListener('submit', (event) => {
			event.preventDefault();
			if (!saveUrl) {
				return;
			}
			let valid = true;
			selects.forEach((select) => {
				if (!validateSelect(select)) {
					valid = false;
				}
			});
			if (!valid) {
				setStatus(status, strings.invalidSort, 'error');
				return;
			}
			setStatus(status, '', 'saving');
			apiFetch(saveUrl, 'PUT', requestToken(form), gatherPayload(form))
				.then((response) => {
					if (!response.ok) {
						throw new Error('prefs-save-failed:' + response.status);
					}
					selects.forEach((select) => {
						select.setAttribute('data-ac-original', select.value);
					});
					// Turning continuity off also removes the synced state.
					if (hadContinuity && continuityBox && !continuityBox.checked && deleteUrl) {
						return apiFetch(deleteUrl, 'DELETE', requestToken(form));
					}
					return response;
				})
				.then(() => setStatus(status, strings.saved, 'saved'))
				.catch(() => setStatus(status, strings.saveFailed, 'error'));
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
