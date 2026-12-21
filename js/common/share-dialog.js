/**
 * Playlist sharing UI (IN-05 / BE-12).
 *
 * Server contract (BE-07):
 *  - GET    /api/playlists/{id}/shares?limit=&offset=  → { shares, total }
 *  - POST   /api/playlists/{id}/shares                { shareType, shareWith, permission }
 *  - DELETE /api/playlists/{id}/shares/{shareId}
 *  - GET    /api/collaborators?q=                     → { users, groups, hasMore }
 *           entries { label, value: { shareType, shareWith } }
 *
 * Only the owner manages shares; edit recipients cannot re-share. The
 * recipient is always picked via the collaborator search — never typed
 * as a raw UID (directory-picker contract).
 */
(function () {
	'use strict';

	const C = () => window.AudioCheckComponents;
	const PERMISSION = { READ: 1, EDIT: 2, OWNER: 3 };
	const SHARE_PAGE = 25;

	function isSharedPlaylist(pl) {
		return !!(pl && pl.shared === true);
	}

	function playlistPermission(pl) {
		if (!pl || pl.permission == null) {
			return isSharedPlaylist(pl) ? PERMISSION.READ : PERMISSION.OWNER;
		}
		return Number(pl.permission);
	}

	/** Owner (or unset permission on an owned row) manages shares. */
	function canManageShares(pl) {
		return !!pl && !isSharedPlaylist(pl) && playlistPermission(pl) >= PERMISSION.OWNER;
	}

	/** Owner or edit-recipient may mutate items. */
	function canEditPlaylist(pl) {
		return !isSharedPlaylist(pl) || playlistPermission(pl) >= PERMISSION.EDIT;
	}

	function permissionLabel(permission) {
		return Number(permission) === PERMISSION.EDIT
			? t('audiocheck', 'Can edit')
			: t('audiocheck', 'Can view');
	}

	function shareTypeLabel(shareType) {
		return shareType === 'group'
			? t('audiocheck', 'Group')
			: t('audiocheck', 'User');
	}

	/**
	 * Pure payload builder (contract-tested).
	 * @returns {object|null} { shareType, shareWith, permission } or null.
	 */
	function buildShareBody(input) {
		if (!input) return null;
		const shareType = String(input.shareType || '');
		if (shareType !== 'user' && shareType !== 'group') return null;
		const shareWith = String(input.shareWith || '').trim();
		if (!shareWith || shareWith.length > 64) return null;
		const permission = Number(input.permission);
		if (permission !== PERMISSION.READ && permission !== PERMISSION.EDIT) return null;
		return { shareType, shareWith, permission };
	}

	function collaboratorItems(data) {
		const items = [];
		((data && data.users) || []).forEach((u) => {
			const v = u && u.value;
			if (!v || !v.shareWith) return;
			items.push({
				id: 'user:' + v.shareWith,
				displayName: String(u.label || v.shareWith),
				shareType: 'user',
				shareWith: String(v.shareWith),
			});
		});
		((data && data.groups) || []).forEach((g) => {
			const v = g && g.value;
			if (!v || !v.shareWith) return;
			items.push({
				id: 'group:' + v.shareWith,
				displayName: String(g.label || v.shareWith),
				shareType: 'group',
				shareWith: String(v.shareWith),
			});
		});
		return items;
	}

	function shareRow(share, onRevoked) {
		const el = C().el;
		const li = el('li', { className: 'ac-share-row' });
		const meta = el('div', { className: 'ac-share-row__meta' });
		meta.appendChild(el('span', {
			className: 'ac-share-row__name',
			text: share.displayName || share.shareWith || '',
		}));
		const badges = el('span', { className: 'ac-share-row__badges' });
		badges.appendChild(el('span', {
			className: 'ac-badge ac-badge--muted',
			text: shareTypeLabel(share.shareType),
		}));
		badges.appendChild(el('span', {
			className: 'ac-badge ac-badge--muted',
			text: permissionLabel(share.permission),
		}));
		meta.appendChild(badges);
		li.appendChild(meta);
		li.appendChild(el('button', {
			type: 'button',
			className: 'ac-btn ac-btn--compact ac-share-row__revoke',
			text: t('audiocheck', 'Revoke'),
			attrs: {
				'aria-label': t('audiocheck', 'Revoke share for {name}', {
					name: String(share.displayName || share.shareWith || ''),
				}),
			},
			onClick: () => {
				C().confirmDialog({
					title: t('audiocheck', 'Revoke share?'),
					message: t('audiocheck', '{name} loses access to this playlist.', {
						name: String(share.displayName || share.shareWith || ''),
					}),
					confirmLabel: t('audiocheck', 'Revoke share'),
					danger: true,
					onConfirm: async () => {
						await AudioCheckApi.del(
							'/apps/audiocheck/api/playlists/{id}/shares/{shareId}',
							null,
							{ params: { id: share.playlistId, shareId: share.id } },
						);
						AudioCheckMessaging.toast(t('audiocheck', 'Share revoked.'));
						onRevoked();
					},
				});
			},
		}));
		return li;
	}

	function shareListBlock(playlistId, statusEl) {
		const el = C().el;
		const wrap = el('div', { className: 'ac-share-list' });
		const list = el('ul', { className: 'ac-share-rows' });
		const moreWrap = el('div', { className: 'ac-share-list__more' });
		wrap.appendChild(list);
		wrap.appendChild(moreWrap);
		let offset = 0;
		let total = 0;

		function loadMore(reset) {
			if (reset) {
				offset = 0;
				list.replaceChildren();
				moreWrap.replaceChildren();
			}
			if (statusEl) statusEl.textContent = t('audiocheck', 'Loading…');
			return AudioCheckApi.get(
				'/apps/audiocheck/api/playlists/{id}/shares',
				{ limit: SHARE_PAGE, offset },
				{ params: { id: playlistId } },
			).then((data) => {
				const shares = data.shares || data.items || [];
				total = data.total != null ? data.total : (offset + shares.length);
				shares.forEach((share) => {
					share.playlistId = share.playlistId || playlistId;
					list.appendChild(shareRow(share, () => loadMore(true)));
				});
				offset = list.children.length;
				moreWrap.replaceChildren();
				if (offset < total) {
					moreWrap.appendChild(el('button', {
						type: 'button',
						className: 'ac-btn ac-btn--secondary ac-btn--compact',
						text: t('audiocheck', 'Load more'),
						onClick: () => loadMore(false),
					}));
				}
				if (statusEl) {
					statusEl.textContent = total === 0
						? t('audiocheck', 'Not shared with anyone yet.')
						: '';
				}
			}).catch((e) => {
				if (statusEl) statusEl.textContent = e.message || t('audiocheck', 'Request failed.');
			});
		}

		loadMore(true);
		return { wrap, reload: () => loadMore(true) };
	}

	/**
	 * Open the share dialog for an owned playlist.
	 * @param {{ id:number, name:string }} playlist
	 */
	function open(playlist) {
		const playlistId = playlist && (playlist.id || playlist.playlistId);
		if (!playlistId) return;
		const el = C().el;
		let picked = null;
		let recipientChip = null;
		let shareBtn = null;
		let permission = PERMISSION.READ;

		C().openModal({
			title: t('audiocheck', 'Share “{name}”', { name: String(playlist.name || '') }),
			dialogClass: 'ac-modal__dialog--wide',
			hideDefaultActions: true,
			render(ctx) {
				const closeModal = ctx && typeof ctx.close === 'function' ? ctx.close : function () {};
				const root = el('div', { className: 'ac-share-dialog' });
				const statusEl = el('p', {
					className: 'ac-field__hint ac-share-dialog__status',
					attrs: { role: 'status', 'aria-live': 'polite' },
				});

				/* --- add-recipient form ----------------------------------- */
				const form = el('div', { className: 'ac-share-form' });
				const inputId = 'ac-share-recipient';
				form.appendChild(el('label', {
					attrs: { for: inputId },
					text: t('audiocheck', 'Person or group'),
				}));
				const inputWrap = el('div', { className: 'ac-entity-picker ac-share-form__picker' });
				const input = el('input', {
					type: 'text',
					id: inputId,
					className: 'ac-input',
					attrs: {
						autocomplete: 'off',
						placeholder: t('audiocheck', 'Search people or groups…'),
					},
				});
				const suggest = el('div', {
					className: 'ac-entity-picker__suggest',
					attrs: { hidden: true },
				});
				suggest.id = inputId + '-suggest';
				inputWrap.appendChild(input);
				inputWrap.appendChild(suggest);
				form.appendChild(inputWrap);

				recipientChip = el('p', { className: 'ac-share-recipient', attrs: { hidden: true } });

				const permGroup = el('div', {
					className: 'ac-share-form__perm',
					attrs: { role: 'radiogroup', 'aria-label': t('audiocheck', 'Permission') },
				});
				[
					{ value: PERMISSION.READ, label: t('audiocheck', 'Can view') },
					{ value: PERMISSION.EDIT, label: t('audiocheck', 'Can edit') },
				].forEach((opt) => {
					const radio = el('input', {
						type: 'radio',
						name: 'ac-share-permission',
						value: String(opt.value),
						checked: opt.value === PERMISSION.READ,
					});
					radio.id = 'ac-share-perm-' + opt.value;
					radio.addEventListener('change', () => { permission = opt.value; });
					const optWrap = el('div', { className: 'ac-share-form__perm-option' });
					optWrap.appendChild(radio);
					optWrap.appendChild(el('label', { attrs: { for: radio.id }, text: opt.label }));
					permGroup.appendChild(optWrap);
				});

				shareBtn = el('button', {
					type: 'button',
					className: 'ac-btn ac-btn--primary',
					text: t('audiocheck', 'Share'),
					disabled: true,
					onClick: async () => {
						const body = buildShareBody({
							shareType: picked && picked.shareType,
							shareWith: picked && picked.shareWith,
							permission,
						});
						if (!body) {
							statusEl.textContent = t('audiocheck', 'Pick a person or group first.');
							return;
						}
						shareBtn.disabled = true;
						try {
							await AudioCheckApi.post(
								'/apps/audiocheck/api/playlists/{id}/shares',
								body,
								{ params: { id: playlistId } },
							);
							AudioCheckMessaging.toast(t('audiocheck', 'Playlist shared.'));
							setPicked(null);
							listBlock.reload();
						} catch (e) {
							statusEl.textContent = '';
							AudioCheckMessaging.toast(e.message || t('audiocheck', 'Request failed.'), 'error');
						} finally {
							shareBtn.disabled = !picked;
						}
					},
				});

				form.appendChild(recipientChip);
				form.appendChild(permGroup);
				form.appendChild(shareBtn);
				root.appendChild(form);
				root.appendChild(statusEl);

				/* --- existing shares -------------------------------------- */
				root.appendChild(el('h3', {
					className: 'ac-share-list__heading',
					text: t('audiocheck', 'Shared with'),
				}));
				const listBlock = shareListBlock(playlistId, statusEl);
				root.appendChild(listBlock.wrap);

				const footer = el('div', { className: 'ac-modal__inline-actions' });
				footer.appendChild(el('button', {
					type: 'button',
					className: 'ac-btn',
					text: t('audiocheck', 'Close'),
					onClick: () => closeModal(false),
				}));
				root.appendChild(footer);

				function setPicked(item) {
					picked = item;
					recipientChip.hidden = !item;
					recipientChip.replaceChildren();
					if (item) {
						recipientChip.appendChild(el('span', {
							className: 'ac-share-recipient__name',
							text: item.displayName + ' (' + shareTypeLabel(item.shareType) + ')',
						}));
						recipientChip.appendChild(el('button', {
							type: 'button',
							className: 'ac-btn ac-btn--text ac-share-recipient__remove',
							text: t('audiocheck', 'Remove'),
							attrs: {
								'aria-label': t('audiocheck', 'Remove selected recipient'),
							},
							onClick: () => setPicked(null),
						}));
					}
					shareBtn.disabled = !item;
				}

				if (window.AudioCheckEntityPicker) {
					AudioCheckEntityPicker.bindCombobox({
						input,
						suggest,
						minLen: 1,
						isTaken: (id) => !!(picked && picked.shareType + ':' + picked.shareWith === id),
						strings: {
							noResults: t('audiocheck', 'No matches.'),
							searchErrorNetwork: t('audiocheck', 'Could not reach the server.'),
							searchErrorServer: t('audiocheck', 'Search failed.'),
						},
						fetchItems: (q) => AudioCheckApi
							.get('/apps/audiocheck/api/collaborators', { q })
							.then((data) => ({ items: collaboratorItems(data) })),
						onPick: (entry) => {
							const sep = String(entry.id).indexOf(':');
							if (sep <= 0) return;
							setPicked({
								shareType: String(entry.id).slice(0, sep),
								shareWith: String(entry.id).slice(sep + 1),
								displayName: entry.displayName,
							});
						},
					});
				}
				setTimeout(() => input.focus(), 50);
				return root;
			},
		});
	}

	window.AudioCheckShareDialog = {
		PERMISSION,
		isSharedPlaylist,
		playlistPermission,
		canManageShares,
		canEditPlaylist,
		permissionLabel,
		shareTypeLabel,
		buildShareBody,
		collaboratorItems,
		open,
	};
})();
