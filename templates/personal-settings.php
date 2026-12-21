<?php
/**
 * Personal settings (SPEC IN-08) + "Pair a device" block (IN-07).
 *
 * - Denied users render absolutely nothing (IN-08-AC-2): guard before output.
 * - The form posts to the existing prefs endpoint; js/personal-settings.js
 *   intercepts the submit, validates the sort selects against
 *   data-ac-allowed, and PUTs JSON with the CSRF token.
 * - The pairing payload is the trusted base URL only — never credentials,
 *   a token or the user name (IN-07-AC-3). #ac-personal-qr is the client-side
 *   QR mount point; the deep link is always visible as text (IN-07 fallback).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */
if (empty($_['hasAccess'])) {
	return;
}

$optionValues = static function (array $options): string {
	$values = [];
	foreach ($options as $option) {
		$values[] = is_array($option) ? (string)($option['value'] ?? '') : '';
	}
	return implode(',', $values);
};
$trackOptions = is_array($_['trackSortOptions'] ?? null) ? $_['trackSortOptions'] : [];
$collectionOptions = is_array($_['collectionSortOptions'] ?? null) ? $_['collectionSortOptions'] : [];

if (function_exists('style')) {
	style('audiocheck', 'app');
}
if (function_exists('script')) {
	script('audiocheck', 'personal-settings');
}
?>
<div class="section ac-personal-settings" id="ac-personal-settings">
	<h2><?php p($l->t('AudioCheck')); ?></h2>

	<form id="ac-personal-settings-form" class="ac-form" method="post"
		action="<?php p((string)($_['saveUrl'] ?? '')); ?>"
		data-ac-prefs-url="<?php p((string)($_['saveUrl'] ?? '')); ?>" novalidate>
		<input type="hidden" name="requesttoken" value="<?php p((string)($_['requesttoken'] ?? '')); ?>">

		<fieldset class="ac-fieldset">
			<legend class="ac-fieldset__legend"><?php p($l->t('Playback')); ?></legend>

			<div class="ac-form-row">
				<input type="hidden" name="resumeOnOpen" value="0">
				<input type="checkbox" class="checkbox" id="ac-personal-resume" name="resumeOnOpen"
					value="1"<?php if (!empty($_['resumeOnOpen'])) { echo ' checked'; } ?>>
				<label for="ac-personal-resume"><?php p($l->t('Resume playback where I left off')); ?></label>
			</div>

			<div class="ac-form-row">
				<input type="hidden" name="showGlobalMiniPlayer" value="0">
				<input type="checkbox" class="checkbox" id="ac-personal-mini-player" name="showGlobalMiniPlayer"
					value="1"<?php if (!empty($_['showGlobalMiniPlayer'])) { echo ' checked'; } ?>>
				<label for="ac-personal-mini-player"><?php p($l->t('Show the mini player on other pages')); ?></label>
			</div>

			<div class="ac-form-row">
				<label for="ac-personal-track-sort"><?php p($l->t('Default track sort')); ?></label>
				<select id="ac-personal-track-sort" name="defaultTrackSort"
					data-ac-original="<?php p((string)($_['defaultTrackSort'] ?? '')); ?>"
					data-ac-allowed="<?php p($optionValues($trackOptions)); ?>"
					aria-describedby="ac-personal-track-sort-error">
					<?php foreach ($trackOptions as $option): ?>
					<option value="<?php p((string)($option['value'] ?? '')); ?>"<?php if (($option['value'] ?? '') === ($_['defaultTrackSort'] ?? '')) { echo ' selected'; } ?>><?php p((string)($option['label'] ?? '')); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="ac-field-error" id="ac-personal-track-sort-error" role="alert" hidden></p>
			</div>

			<div class="ac-form-row">
				<label for="ac-personal-collection-sort"><?php p($l->t('Default collection sort')); ?></label>
				<select id="ac-personal-collection-sort" name="defaultCollectionSort"
					data-ac-original="<?php p((string)($_['defaultCollectionSort'] ?? '')); ?>"
					data-ac-allowed="<?php p($optionValues($collectionOptions)); ?>"
					aria-describedby="ac-personal-collection-sort-error">
					<?php foreach ($collectionOptions as $option): ?>
					<option value="<?php p((string)($option['value'] ?? '')); ?>"<?php if (($option['value'] ?? '') === ($_['defaultCollectionSort'] ?? '')) { echo ' selected'; } ?>><?php p((string)($option['label'] ?? '')); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="ac-field-error" id="ac-personal-collection-sort-error" role="alert" hidden></p>
			</div>
		</fieldset>

		<fieldset class="ac-fieldset">
			<legend class="ac-fieldset__legend"><?php p($l->t('Sync across devices')); ?></legend>
			<div class="ac-form-row"
				data-ac-sync-url="<?php p((string)($_['syncUrl'] ?? '')); ?>"
				data-ac-delete-url="<?php p((string)($_['deleteUrl'] ?? '')); ?>">
				<input type="hidden" name="continuityEnabled" value="0">
				<input type="checkbox" class="checkbox" id="ac-personal-continuity" name="continuityEnabled"
					value="1"<?php if (!empty($_['continuityEnabled'])) { echo ' checked'; } ?>>
				<label for="ac-personal-continuity"><?php p($l->t('Keep my playback position and playlists in sync')); ?></label>
			</div>
			<p id="ac-personal-continuity-note" class="ac-form-row__hint">
				<?php p($l->t('Only your listening progress and playlists are synced. Your audio files stay where they are.')); ?>
			</p>
		</fieldset>

		<div class="ac-actions">
			<button type="submit" id="ac-personal-save" class="ac-btn ac-btn--primary"><?php p($l->t('Save')); ?></button>
			<p id="ac-personal-status" class="ac-autosave-status" role="status" aria-live="polite"></p>
		</div>
	</form>

	<section class="ac-personal-pairing" aria-labelledby="ac-personal-pairing-h">
		<h3 id="ac-personal-pairing-h"><?php p($l->t('Pair a device')); ?></h3>
		<div id="ac-personal-qr" class="ac-personal-qr"
			data-ac-qr-payload="<?php p((string)($_['pairingDeepLink'] ?? '')); ?>"
			role="img" aria-label="<?php p($l->t('QR code that opens AudioCheck on your server')); ?>"><?php
			if (!empty($_['pairingDeepLink']) && class_exists(\splitbrain\phpQRCode\QRCode::class)) {
				// QRCode::svg() returns markup built from the payload's bits only —
				// no user-controlled HTML ever reaches this output.
				print \splitbrain\phpQRCode\QRCode::svg((string)$_['pairingDeepLink'], ['s' => 'qrm']);
			}
		?></div>
		<p><?php p($l->t('Open AudioCheck on your phone, or scan this code with any QR scanner — the app opens its login with this server filled in.')); ?></p>
		<p><code id="ac-personal-pairing-link"><?php p((string)($_['pairingDeepLink'] ?? '')); ?></code></p>
		<p><?php p($l->t('Server:')); ?> <code id="ac-personal-server-url"><?php p((string)($_['serverUrl'] ?? '')); ?></code></p>
	</section>

	<section class="ac-personal-links" aria-labelledby="ac-personal-links-h">
		<h3 id="ac-personal-links-h"><?php p($l->t('Open AudioCheck')); ?></h3>
		<p>
			<a class="ac-btn ac-btn--secondary" href="<?php p((string)($_['appUrl'] ?? '')); ?>"><?php p($l->t('Open AudioCheck')); ?></a>
			<a class="ac-btn ac-btn--ghost" href="<?php p((string)($_['mobileUrl'] ?? '')); ?>"><?php p($l->t('Get the mobile app')); ?></a>
			<?php if (!empty($_['playStoreListed'])): ?>
			<a class="ac-btn ac-btn--ghost" href="<?php p((string)$_['playStoreUrl']); ?>"
				target="_blank" rel="noopener noreferrer"><?php p($l->t('AudioCheck on Google Play')); ?></a>
			<?php endif; ?>
		</p>
	</section>
</div>
