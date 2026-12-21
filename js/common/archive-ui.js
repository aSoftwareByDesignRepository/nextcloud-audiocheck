/**
 * Audiobook archive UI (UX-02 / BE-12).
 *
 * Server contract (BE-02):
 *  - GET  /api/archived?kind=          → { items: rows } or array rows
 *  - POST /api/archived                { collectionKey, label, kind }
 *  - POST /api/archived/restore        { collectionKey }
 *
 * The collectionKey is used verbatim from the listing payload — never
 * re-derived client-side (DEV-6). Row-unavailable detection is defensive:
 * whichever truthy flag the rebuilt backend sends wins.
 */
(function () {
	'use strict';

	const C = () => window.AudioCheckComponents;

	function isRowUnavailable(row) {
		return !!(row && (
			row.available === false
			|| row.unavailable === true
			|| row.exists === false
			|| row.missing === true
		));
	}

	function toastContainer() {
		let container = document.getElementById('ac-toasts');
		if (!container) {
			container = document.createElement('div');
			container.id = 'ac-toasts';
			container.className = 'ac-toasts';
			container.setAttribute('aria-live', 'polite');
			document.body.appendChild(container);
		}
		return container;
	}

	/**
	 * Toast with action buttons ("Undo" / "View archived") — the stock
	 * messaging toast is text-only, but UX-02 requires a follow-up action
	 * and UXL-4 a 5 s undo window.
	 */
	function actionToast(message, actions, ttl) {
		const el = C().el;
		const toast = el('div', {
			className: 'ac-toast ac-toast--info ac-toast--actions',
			attrs: { role: 'status' },
		});
		toast.appendChild(el('span', { className: 'ac-toast__text', text: message }));
		const btns = el('span', { className: 'ac-toast__actions' });
		(actions || []).forEach((action) => {
			btns.appendChild(el('button', {
				type: 'button',
				className: 'ac-toast__action ac-btn--text',
				text: action.label,
				onClick: () => {
					toast.remove();
					action.onClick();
				},
			}));
		});
		const close = el('button', {
			type: 'button',
			className: 'ac-toast__close',
			text: '×',
			attrs: { 'aria-label': t('audiocheck', 'Dismiss') },
			onClick: () => toast.remove(),
		});
		toast.appendChild(btns);
		toast.appendChild(close);
		toastContainer().appendChild(toast);
		window.setTimeout(() => {
			if (toast.parentNode) toast.remove();
		}, typeof ttl === 'number' ? ttl : 5000);
		return toast;
	}

	function restore(collectionKey) {
		return AudioCheckApi.post('/apps/audiocheck/api/archived/restore', { collectionKey });
	}

	function openArchivedView() {
		if (window.AudioCheckRouter) {
			AudioCheckRouter.navigate('audiobooks', { tab: 'archived' }, true);
		}
	}

	/**
	 * Archive a collection. Unfinished books get the mandated confirm
	 * ("You have not finished this book. Archive anyway?" — UX-02-AC-5).
	 * @returns {Promise<boolean>} true when the archive write succeeded.
	 */
	async function archive(input, onArchived) {
		const collectionKey = input && input.collectionKey;
		if (!collectionKey) return false;
		if (!input.fullyListened) {
			const ok = await C().confirmDialog({
				title: t('audiocheck', 'Archive book?'),
				message: t('audiocheck', 'You have not finished this book. Archive anyway?'),
				confirmLabel: t('audiocheck', 'Archive'),
			});
			if (!ok) return false;
		}
		await AudioCheckApi.post('/apps/audiocheck/api/archived', {
			collectionKey,
			label: String(input.label || ''),
			kind: String(input.kind || 'audiobook'),
		});
		if (typeof onArchived === 'function') onArchived();
		actionToast(t('audiocheck', 'Archived.'), [
			{
				label: t('audiocheck', 'Undo'),
				onClick: () => {
					restore(collectionKey)
						.then(() => {
							AudioCheckMessaging.toast(t('audiocheck', 'Restored.'));
							if (typeof onArchived === 'function') onArchived();
						})
						.catch((e) => AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error'));
				},
			},
			{ label: t('audiocheck', 'View archived'), onClick: openArchivedView },
		], 5000);
		return true;
	}

	/** Compact archive button mounted next to a collection card. */
	function cardAction(input, onArchived) {
		const el = C().el;
		const btn = el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--text ac-card-archive',
			text: t('audiocheck', 'Archive'),
			attrs: {
				'aria-label': t('audiocheck', 'Archive {title}', { title: String(input.label || '') }),
			},
			onClick: async () => {
				btn.disabled = true;
				try {
					await archive(input, onArchived);
				} catch (e) {
					AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
				} finally {
					btn.disabled = false;
				}
			},
		});
		return btn;
	}

	/** Archive button for the collection-detail sheet header actions. */
	function mountDetailAction(actionsEl, input, onArchived) {
		if (!actionsEl) return;
		const el = C().el;
		const btn = el('button', {
			type: 'button',
			className: 'ac-btn ac-collection-detail__archive',
			onClick: async () => {
				btn.disabled = true;
				try {
					await archive(input, onArchived);
				} catch (e) {
					AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
				} finally {
					btn.disabled = false;
				}
			},
		});
		if (window.AudioCheckIcons) {
			btn.appendChild(window.AudioCheckIcons.createSvg('history'));
		}
		btn.appendChild(el('span', { className: 'ac-btn__label', text: t('audiocheck', 'Archive') }));
		actionsEl.appendChild(btn);
	}

	function archivedRow(row, onRestored) {
		const el = C().el;
		const li = el('li', {
			className: 'ac-archived-row' + (isRowUnavailable(row) ? ' ac-archived-row--unavailable' : ''),
		});
		const meta = el('div', { className: 'ac-archived-row__meta' });
		meta.appendChild(el('span', {
			className: 'ac-archived-row__label',
			text: row.label || t('audiocheck', 'Book'),
		}));
		const sub = [];
		if (row.archivedAt) {
			// Server timestamps may arrive in s or ms — normalize.
			const at = Number(row.archivedAt);
			const ms = at > 0 && at < 1e12 ? at * 1000 : at;
			sub.push(t('audiocheck', 'Archived {time}', {
				time: new Date(ms).toLocaleDateString(),
			}));
		}
		if (isRowUnavailable(row)) {
			sub.push(t('audiocheck', 'Files no longer found'));
		}
		if (sub.length) {
			meta.appendChild(el('span', { className: 'ac-archived-row__sub', text: sub.join(' · ') }));
		}
		li.appendChild(meta);
		const restoreBtn = el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--compact',
			text: t('audiocheck', 'Restore'),
			attrs: {
				'aria-label': t('audiocheck', 'Restore {title}', { title: String(row.label || '') }),
			},
			onClick: async () => {
				restoreBtn.disabled = true;
				try {
					await restore(row.collectionKey);
					AudioCheckMessaging.toast(t('audiocheck', 'Restored.'));
					onRestored();
				} catch (e) {
					AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
					restoreBtn.disabled = false;
				}
			},
		});
		li.appendChild(restoreBtn);
		return li;
	}

	function rowList(payload) {
		if (Array.isArray(payload)) return payload;
		return (payload && (payload.items || payload.rows || payload.archived)) || [];
	}

	/**
	 * Render the "Archived" tab panel: rows with Restore plus the
	 * "Clean up unavailable archived books" lifecycle action (UX-02).
	 */
	function renderArchivedPanel(panel, opts) {
		const el = C().el;
		const kind = opts && opts.kind ? opts.kind : 'audiobook';
		const statusEl = opts && opts.statusEl ? opts.statusEl : null;
		const onChanged = opts && typeof opts.onChanged === 'function' ? opts.onChanged : function () {};

		function setStatus(text) {
			if (statusEl) statusEl.textContent = text;
		}

		function load() {
			setStatus(t('audiocheck', 'Loading…'));
			C().setBusy(panel, true);
			AudioCheckApi.get('/apps/audiocheck/api/archived', { kind }).then((data) => {
				C().setBusy(panel, false);
				panel.replaceChildren();
				const rows = rowList(data);
				onChanged();
				if (!rows.length) {
					panel.appendChild(C().emptyState(
						t('audiocheck', 'No archived books'),
						t('audiocheck', 'Finished books you archive from the book list appear here.'),
						{ icon: 'audiobook', variant: 'section' },
					));
					setStatus('');
					return;
				}
				const missing = rows.filter(isRowUnavailable);
				if (missing.length) {
					const cleanBtn = el('button', {
						type: 'button',
						className: 'ac-btn ac-btn--secondary ac-archived__cleanup',
						text: t('audiocheck', 'Clean up unavailable archived books'),
						onClick: () => {
							C().confirmDialog({
								title: t('audiocheck', 'Remove archived entries?'),
								message: t('audiocheck', '{count} archived books no longer have files. Remove their archive entries? Your files stay untouched.', { count: String(missing.length) }),
								confirmLabel: t('audiocheck', 'Remove entries'),
								danger: true,
								onConfirm: async () => {
									for (const row of missing) {
										await restore(row.collectionKey);
									}
									AudioCheckMessaging.toast(t('audiocheck', 'Unavailable archive entries removed.'));
									load();
								},
							});
						},
					});
					panel.appendChild(el('div', { className: 'ac-archived__notice' }, [
						el('p', {
							className: 'ac-field__hint',
							text: t('audiocheck', '{count} archived books no longer have matching files.', { count: String(missing.length) }),
						}),
						cleanBtn,
					]));
				}
				const list = el('ul', { className: 'ac-archived-list' });
				rows.forEach((row) => {
					list.appendChild(archivedRow(row, load));
				});
				panel.appendChild(list);
				setStatus(rows.length === 1
					? t('audiocheck', '1 archived book')
					: t('audiocheck', '{count} archived books', { count: String(rows.length) }));
			}).catch((e) => {
				C().setBusy(panel, false);
				panel.replaceChildren();
				panel.appendChild(C().loadErrorState(
					t('audiocheck', 'Could not load archived books'),
					(e && e.message) || t('audiocheck', 'Request failed.'),
					load,
					{ icon: 'audiobook', variant: 'section' },
				));
				setStatus('');
			});
		}

		load();
	}

	function fetchCount(kind) {
		return AudioCheckApi.get('/apps/audiocheck/api/archived', { kind })
			.then((data) => {
				if (data && typeof data.total === 'number') return data.total;
				return rowList(data).length;
			})
			.catch(() => 0);
	}

	window.AudioCheckArchiveUi = {
		archive,
		restore,
		cardAction,
		mountDetailAction,
		renderArchivedPanel,
		fetchCount,
		openArchivedView,
		isRowUnavailable,
	};
})();
