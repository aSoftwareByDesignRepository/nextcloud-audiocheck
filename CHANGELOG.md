# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.3.19 - 2026-12-21

### Added

- Share playlists with other users and groups on the server, with read or edit permission, plus a "Shared with me" overview
- Bookmarks: save listening positions with notes from the player and manage them in a dedicated view
- Archive finished audiobooks to keep the library tidy; restore them from the Archived view
- Personal settings page: default sort order for track lists and collections, optional cross-device progress sync (continuity), and QR pairing for the companion app
- Book-order sorting for track lists ("track" sort: disc number, track number, natural title)
- Series filter on the collections API (`GET /api/collections?series=<name>`)
- Unified search provider, activity entries and notifications for shares and scan failures
- Screenshot matrix extended with long-locale and high-contrast cells

### Changed

- Playlists now allow the same track more than once (the unique constraint was dropped); reordering remains stable
- User deletion now also purges shares, continuity data, bookmarks and archived markers

### Fixed

- Scan-failure notifications were never wired into the scan service and could not fire

## 1.3.18 - 2026-12-19

### Fixed

- Chunk listened-map queries so folders with more than 1000 tracks stay under the database expression-list limit

### Changed

- Internal test maintenance.

## 1.3.17 - 2026-12-17

### Changed

- Internal improvements and maintenance.

## 1.3.16 - 2026-12-16

### Fixed

- disambiguate duplicate translations and restore key order
- catalog server API errors and transfer runtime strings
- announce new-tab behavior on external action links
- resync self-contained dropzone focus ring
- punctuate public app copy naturally
- keep the hidden file input clipped under NC core CSS
- repair plural metadata and serialize policy-mutating e2e
- complete and fix Chinese (zh_CN/zh_TW) translations
- VerifyDeployedTree guard update + DI factory arity fix
- range response factory + deployed-tree repair gate
- allow occ app:remove in UninstallRepairFlow (pack sync)
- drop dead OC.generateUrl fallback in now-playing redirect
- harden snapshot/restore deletes; test guard raises rotation clamp
- keep 'Check Partner' brand literal in all locales
- label-register heal across 11 catalogs (participle/imperative leads)
- complete 1.3.15 version bump in version+package.json
- re-sync pack vs hardened donor + ship ApiTrait
- es usted-corruption heals + it/nl label consistency

### Added

- fill store descriptions + summaries to 15 locales
- scrub preview/commit split + commit-anchored progress saves

### Changed

- resync app-feedback, config-transfer and support-us consumer copies
- resync support-us/license l10n outputs
- ds-chrome surface + transfer spec updates + store metadata
- disambiguate bare-class locators structurally
- resync config-transfer disclosure affordance
- resync shared engine (apply locks released post-commit, REPLACE wipe in locked window)
- rewrite ZH-Hant app-store texts (summary/description)
- rewrite ZH app-store texts (summary/description)
- rewrite RU app-store texts (summary/description)
- rewrite TR app-store texts (summary/description)
- rewrite NB app-store texts (summary/description)
- rewrite DA app-store texts (summary/description)
- rewrite SV app-store texts (summary/description)
- rewrite PT app-store texts (summary/description)
- rewrite PL app-store texts (summary/description)
- rewrite IT app-store texts (summary/description)
- rewrite NL app-store texts (summary/description)
- rewrite ES app-store texts (summary/description)
- rewrite FR app-store texts (summary/description)
- rewrite DE+EN app-store texts (summary/description)
- resync config-transfer dropzone
- register harmonization — cohort-aligned address forms, key-order sync
- re-sync pack drift (config-transfer/license-page/support-us)
- add full AGPL-3.0 license text
- log + backstop silent cleanup failures in sort-ux specs
- resync shared packs + l10n regeneration

## 1.3.15 - 2026-11-28

### Fixed

- Fatal "Cannot redeclare class getID3" breaking mp3 uploads (incl. desktop
  client) when another app vendoring getID3 is installed — e.g. Music
  (GH issue #14). getID3 now ships prefix-scoped as `AudioCheck_*`
  (classes, constants and dynamically-built class names) via Strauss, so
  both copies coexist regardless of load order.
- Composer bridge loads the prefixed autoloader explicitly and keeps app
  dependencies appended so server OCP/OC classes always win.
- Release build refuses to ship a stale or missing `vendor-prefixed/`
  tree (fails loudly when it disagrees with composer.lock).

## 1.3.14 - 2026-11-13

### Fixed

- re-sync pack — dialog.ac-dialog element qualifier on ≤480px full-bleed rule
- margin:auto on pack dialog — NC core reset uncenters top-layer dialogs
- overlay close-control armor — pin repainted props on toast/modal/mini-player close
- re-sync transfer.css — file-input rule escapes shell specificity tie (2-3-1)
- dead Apply button (bridge path prefix) + pack resync + button armor
- sync config-transfer pack — positional t() interpolation
- sync zh_CN catalog order + CSP 2-arg register() tooling
- pin PHP_SAPI constant guard on NC-bootstrapping seed script

### Added

- config & data transfer — encrypted test→prod pack

### Changed

- transfer dialog top-layer geometry legs — centered ≥481, full-bleed ≤480
- craft-transfer spec, transfer surface contract row, seek-jump race fix
- l10n: catalogue + translate 87 missing runtime strings across all 15 catalogs
- pack re-sync — replace-confirm token width (cramped_form_controls)
- l10n: zh-Hant/zh_TW catalog + locale wiring
- l10n: add zh_CN catalog
- l10n: complete translations across the app language set
- parity script + icons/support-us sync
- derive info.xml version pin from appinfo/version
- repair v1.3.13 section — placement, convention, real bullets

## Unreleased

## 1.3.13 - 2026-11-05

### Added

- Queue sorting on Now playing: order the live queue by name or track number, ascending or descending — the playing track keeps its position in the new order and the result persists through the same session/server queue sync as manual reordering; the active mode is derived from the actual order and clears automatically on manual moves, and sorting is disabled while shuffle is on
- `trackNo`/`discNo` now ride the shared track payload (queue items, playable, track lists) so track-number ordering works on every surface
- Companion app: queue sort picker on Now playing with the same four modes and semantics

### Fixed

- Localization: German track-sort labels read "Titel" instead of "Kapitel"; canonical queue/track/scan/playlist terminology, placeholder-leading strings and label-in-name alignment across the shipped catalogs; pt_BR catalog regression restored; German "Hilfe & Support" menu label restored
- The "Group by folder" library toggle names the content kind — "Group audiobooks by folder" for audiobook libraries, "Group albums by folder" for music libraries, "Group collections by folder" for mixed libraries
- Select controls paint `background-color` on the matching rules instead of the shorthand, so control borders are no longer reset on themed surfaces
- Best-effort delete paths log failures instead of swallowing them in empty catch blocks
- Footer icon candidate guard resolves icons via `IconCatalog::has()` instead of falling back to a generic glyph

### Changed

- Queue writes carry `clientUpdatedAt` — a stale client now gets a stale-write response instead of silently overwriting a newer queue
- Shared feedback-nav-footer partial synced to the family canonical
- App Store screenshots refreshed from clean marketing captures

## 1.3.12 - 2026-10-31

### Added

- Playlist sorting: order a playlist by name or track number, ascending or descending, or return to manual order — the choice is remembered per playlist and the resulting order persists (`PUT /api/playlists/{id}/items/sort`, `ac_playlists.ui_sort`)
- Folder-grouped collections: a per-library toggle groups tracks by the folder they live in — files in one folder stay a single collection even with messy album tags, and disc folders (CD 1, Disc 2, …) roll up to their parent book; switching needs no rescan
- Natural ordering ("2" before "10") for collection titles and playlist names via a shared PHP/JS implementation
- Companion app: playlist sort picker + natural sort, splash-screen brand fix, media-resumption hardening

### Fixed

- fail-closed CAS on app-policy saves — missing policyVersion is a 409
- nav menu labels keep word breaks (overflow-wrap: break-word)
- wire upgrade-backup shared-lock contract onto background jobs

## 1.3.11 - 2026-10-25

### Fixed

- media-boundary migration + l10n donor-bleed/mangle sweep
- Fix literal %s in Support & us intro (shared pack re-sync)
- r3 close-out — status-ink tokens, seek-restore race, revealPageState viewport
- dark-theme accent-ink token + e2e user-state reset

### Changed

- l10n: fix playlist-item mistranslations (fr poste->element, pt_BR ponto->item)
- normalize tarball modes + host-side signature audit (GH #47)
- shared e2e instance-lock harness
- app-feedback footer parity + contract test sync
- Atlas v3.5.15 evaluated tree — NavGate, strict-id routes, toast-dedup, UpgradeBackup hardening
- add UpgradeBackupStateGuard test support; sync contract tests + l10n catalogs

## 1.3.10 - 2026-10-13

### Fixed

- App Store install failure: the 1.3.9 store record was registered with a corrupted signature field, so every installation aborted with "App with id audiocheck has invalid signature". This release is published with a valid signature; installs work again.

### Changed

- Added Portuguese (pt) UI translations alongside Brazilian Portuguese.
- Localization: escape literal % in .json values (PHP vsprintf safety); fixed untranslated/case-only values.
- Internal: comment/migration tidy-up and test support refactor (no behavior change).

## 1.3.9 - 2026-10-10

### Changed

- shared app-feedback render (focus-ring + toast-dedup SSOT)
- Atlas farm v3.5.14: rate-limiter parallel-load fix + DS contrast suite + l10n regen

## 1.3.8 - 2026-10-04

### Fixed

- Mini-player touch targets now meet the 44px floor under Nextcloud core styles.
- Localization: fixed media-playback mistranslations and restored missing nav subtitles; Swedish register cleaned up.
- Uninstall/upgrade repair paths hardened.

### Changed

- Atlas v3.5.14 verification pass: expanded contract coverage; focus preservation extracted to a shared module; store screenshot URLs realigned with the published listing.


### Changed
- Version **1.3.7**.

## 1.3.6 - 2026-09-06

### Fixed
- Global mini-player can be closed: **Close player** stops playback, clears the active queue/session, hides the bar, and restores clickable Files/Photos bottom chrome.
- Closing the bar no longer remounts it from unfinished “continue listening” progress for the rest of the browser session (explicit play re-enables it).
- Global prefs fetch now unwraps `{ prefs }` so `resumeOnOpen` / volume actually apply on Files.
- `[hidden]` on the mini-player is enforced with `display: none !important` so author CSS cannot leave an invisible hit-target overlay.
- Mini-player Bachus pass: idle dock collapses to one calm line; phone layout drops ±30 jumps (kept on Now Playing); Play/Close get unmistakable 44px+ targets; theme/forced-colors safe.
- Prefs boolean coercion: string values like `"false"` / `"no"` / `"off"` no longer enable opt-in flags (PHP truthiness trap).

### Added
- Settings toggle **Show player on other pages** (**default off**, opt-in) — when on, AudioCheck may show the global mini-player on Files/Photos/other apps; when off, nothing is injected.
- Close control on the mini-player (44px touch target, labelled, WCAG-focused).
- E2E gauntlet `tests/e2e/mini-player-ux.spec.js` (idle/active/Close/settings/axe/themes/viewports).

### Changed
- Version **1.3.6**.

## 1.3.5 - 2026-09-04

### Fixed
- Global mini-player on Files/Dashboard: use `OCP.InitialState.loadState` (NC32+) with UTF-8-safe DOM fallback — `.load` was never a function, so the overlay never mounted.
- Restore now waits for user prefs first (`resumeOnOpen` / volume / speed) so server preference races cannot autoplay against the user’s choice.
- Dynamically loaded player scripts are cache-busted with the app `assetVersion`.
- Boot is idempotent; global mode is set before the player stack loads so shortcuts/volume stay scoped to the overlay.
- After browser autoplay blocks resume, Play is visually highlighted (`ac-mini-player--needs-gesture`) and announced politely.

### Changed
- Version **1.3.5**.
- Global overlay shows “Loading playback…” immediately while the player stack loads (no blank multi-second gap).

## 1.3.4 - 2026-09-04

### Changed
- App Store screenshots refreshed against current UI (Library / Music / Playlists / Favorites / Browse / Settings / App settings).
- Version **1.3.4**.

## 1.3.3 - 2026-09-04

### Changed
- Store description no longer advertises the global mini-player (feature remains in the app).
- Version **1.3.3**.

## 1.3.2 - 2026-09-04

### Fixed
- Store copy: UI language list matches shipped `l10n` (11 locales, not EN+DE only).

### Changed
- Version **1.3.2**.

## 1.3.1 - 2026-09-04

### Fixed
- Global mini-player no longer loads full `app.css` on Files/Dashboard (self-contained overlay CSS ~25KB).
- Player JS stack is lazy-loaded only when server/session playback hints exist.
- Cover rate limit uses shared DB table `ac_rate_limits` plus exclusive `ILockingProvider` locks (multi-node / multi-worker safe; fail-closed).

### Changed
- Version **1.3.1**.

## 1.3.0 - 2026-09-04

### Fixed
- **Composer packaging:** add `composer/autoload.php` bridge so Nextcloud loads `vendor/` (getID3). Metadata, duration, chapters and embedded covers work on App Store installs again.
- **Release hygiene:** `make release` runs `composer install --no-dev`, refuses archives without the bridge/getID3, and strips phpunit/OCP stubs from the tarball.
- **Store honesty:** global mini-player now loads on Files/Dashboard/other user pages (access-gated); documented click-to-resume after full navigations.

### Added
- Persistent mini-player overlay outside AudioCheck (`js/global-mini-player.js`, shared partial, WCAG-focused overlay CSS).
- Nextcloud **35** compatibility (`max-version` 35).
- CI gates for the Composer bridge + getID3 autoload.
- Loud error log when getID3 is missing (no more silent empty metadata).
- Composer bridge re-registers ClassLoader **appended** (prevents nextcloud/ocp stubs from shadowing server OCP).
- Global mini-player: no empty loading flash; volume popover stays closed outside AudioCheck.

### Changed
- Version **1.3.0**; requirements Nextcloud 32–35.

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.2.20 - 2026-08-25

### Fixed (Dashboard — Continue desklet icons / theming)
- Ship `app-dashboard.svg` / `app-dark.svg` and `AppIconService`; stop using white header `app.svg` on the dashboard
- Fix `WidgetButton` argument order (link vs label) so “Open AudioCheck” is not replaced by a raw `/index.php/apps/audiocheck/` path
- Register `desklet-nextcloud.css` for theme-safe list icons, 44px touch targets, and focus rings
- Cover placeholder no longer relies on `prefers-color-scheme` (invisible under Nextcloud dark + OS light)

## 1.2.19 - 2026-08-19

### Changed

- **l10n glossary alignment:** corrected wrong translations and standardised button labels across all shipped locales to match the cross-app glossary.
- **Help, Support & Us / Get the App:** WCAG 2.1 AA hardening and translated footer copy for all website footer locales.
- **CI:** collapsed GitHub Actions to a single PHP syntax-only smoke job; full test suites stay local.
- **Nextcloud:** `max-version` remains **34** (current stable **34.0.3**).

## 1.2.18 - 2026-08-13

### Added

- **Locales:** Danish, Spanish, French, Italian, Norwegian Bokmål, Dutch, Polish, Swedish, and Brazilian Portuguese catalogs (`l10n/*.json` / `*.js`) with msgid parity against English.

### Changed

- **l10n parity checker:** `scripts/check-l10n-parity.php` accepts the expanded locale set and stricter catalog checks.
- **Nextcloud:** `max-version` remains **34** (current stable **34.0.3**).

## 1.2.17 - 2026-08-07

### Fixed

- **Browse showed audio outside Library folders** — the catalog no longer indexes or lists tracks that are not under an enabled library root (for example only `Privat/Music` and `Privat/Audiobooks`). File events outside those folders are ignored; moving audio out of a library removes it from AudioCheck (files stay in Nextcloud Files).
- **Removing a library left stale tracks** — deleting a library folder now purges its catalog rows so Browse/Music/Audiobooks update immediately.
- **Empty-library scan no longer walks the whole home** — with no library folders configured, scan clears the catalog instead of falling back to `/`.
- **Folders facet invented parent paths** — Browse → Folders no longer surfaces ancestors above your configured roots (such as `/Privat` or `/`).

### Changed

- **Library UX copy** — clearer remove confirmation and “How it works” steps that state only added folders appear in the library.
- **Nextcloud** — `max-version` remains **34** (current stable **34.0.2**).

### Tests

- Integration coverage for library scope (out-of-library writes, orphan purge, remove-library, folder facets, empty catalog).
- Unit/contract gates and mutation gauntlet for indexing, browse joins, and remove-library purge.

## 1.2.16 - 2026-08-04

### Changed

- **Library folders UX** — folder rows are a single clear line (name, path, track count, Remove). Content type and nested-folder settings live under collapsed **Folder options**.
- **Add folder flow** — no content-type modal; Music / Audiobook / Auto-detect shortcuts, path-based type guessing, and automatic scan after add.
- **Store listing copy** — README and `info.xml` descriptions clarified (free AGPL web app, formats, get-started steps).
- **Nextcloud** — `max-version` remains **34** (current stable **34.0.2**).

### Tests

- Journey + axe WCAG 2.1 AA coverage for the simplified Library surface (`library-folders-ux` / nested-scan e2e and PHPUnit contracts).

## 1.2.15 - 2026-08-02

### Changed

- Packaging release: version bump for App Store / GitHub republish; confirmed Nextcloud `max-version` **34** against latest stable **34.0.2**.

## 1.2.14 - 2026-08-01

### Fixed

- **Nested audiobook folders skipped during scan** (issue #9) — recursive walks no longer drop a book folder that sorts last (or alone) under its author. Layouts like `/Audiobooks/Author/Book/*.mp3` and `/Audiobooks/Author/Book/CD 1/*.mp3` are indexed completely.
- **Scan cursor size on deep trees** — walk position is stored in a compact path+offsets form so deep Author/Book/Chapter stacks stay within the `varchar(4000)` cursor column across resumes.
- **Multi-disc grouping** — untagged files in `CD n` / `Disc n` / `Chapter n` / `Kapitel n` folders group under the parent book and keep disc order.
- **Same-second scan prune** — a new full scan picks a generation strictly newer than any existing `last_seen_at`, so tracks indexed by a file event in the same second are still pruned when the file becomes inaccessible (e.g. share revoke).
- **Batch-boundary infinite rescan** — finishing a library root on an exact `SCAN_BATCH_SIZE` boundary no longer persists an empty walk cursor that restarted the same root forever and skipped prune; pause only while the current root still has work (or before starting the next root).

### Changed

- **Library UX** — clearer “All nested folders” scope, an Author/Book layout tip, and Settings copy that names the nested audiobook pattern.
- **Walk depth cap** — recursive scans stop descending after 32 folder levels (files at that depth still index) to bound pathological nesting.
- **Nextcloud** — `max-version` remains 34 (current stable).

## Unreleased

## 1.2.13 - 2026-07-31

### Added

- **Mini player ±30** — jump back/forward 30 seconds on the mini transport (same contract as Now Playing, keyboard, and MediaSession).
- **Hide mini on Now Playing** — the dock is hidden on Aktuelle Wiedergabe (SSR + SPA) so the full player is the only transport strip.

### Fixed

- **Mini jump aria-labels** — PHP `t()` cannot substitute JS `{seconds}` placeholders; labels use fixed strings plus client hydrate from `SEEK_JUMP_SEC`.
- **Focus / inert when dock hides** — keyboard focus leaves the mini player before it becomes hidden; `inert` blocks interaction while Now Playing is open.
- **No-op relative seek pending** — clearing pending immediately when −/+ does not move `currentTime` (e.g. −30 already at 0) so sticky pending cannot skew the next jump.

### Changed

- **Responsive mini transport** — five-button row stays usable at 320px with ≥44px touch targets for jump controls.

## 1.2.12 - 2026-07-31

### Added

- **Jump back / forward 30 seconds** on Now Playing — podcast-style −30 / +30 beside play (issue #6). Mini player stays simple; open Now Playing for jumps. Keyboard ←/→ and MediaSession seek use 30 seconds.

### Fixed

- **Rapid ±30 seek race (web + mobile)** — relative seeks accumulate against a pending target so double-taps cannot both read a stale clock and land on the same position; absolute scrub / track change cancels in-flight relative seeks.
- **MediaSession seek offset** — OS/browser often advertises 10s; product hard-locks seekbackward/seekforward to 30s to match on-screen controls.

## 1.2.11 - 2026-07-30

### Fixed

- **Fatal on every file move/rename** (issue #7) — `NodeEventListener` called the non-existent `NodeRenamedEvent::getNode()`. Rename events expose `getSource()` / `getTarget()` only; the listener now routes through `ScanService::handleRename()`, updates audio index paths in place, purges cross-storage source ids, and never lets indexing exceptions abort DAV MOVE (copy-without-delete).
- **Folder move index drift** — renaming/moving a folder now rewrites descendant `ac_tracks.rel_path` and matching `ac_libraries.folder_path` prefixes (Nextcloud only emits one event for the folder), then **assigns `library_id` immediately** from the new paths (no waiting on a background scan). Previously unindexed audio that entered a library is discovered with a bounded synchronous walk; only overflow queues a scan.
- **Copied audio never indexed** — `NodeCopiedEvent` is registered; file copies upsert immediately; folder copies use the same bounded index-into-libraries path.
- **`include_subfolders` on path resolve** — library matching for node events now honours non-recursive library roots.
- **User/group delete listeners** — cleanup failures are logged and no longer bubble into the core delete event bus.

## 1.2.10 - 2026-07-21

### Fixed

- **Queue-wide listening speed** — changing speed on Now playing now sticks for the whole queue. The HTML media `load()` algorithm was resetting `playbackRate` to `1×` on every track change because only `playbackRate` (not `defaultPlaybackRate`) was set before `src`/`load()`. Both rates are kept in sync and re-applied after load/play; the UI reads the session speed via `getSpeed()` instead of the audio element.
- **Keyboard speed shortcuts** — `[` / `]` now persist the new rate with the queue/session (same as the speed control).
- **Settings default speed** — saving the default no longer overrides an active listening session mid-queue.

### Changed

- **Now playing speed control** — clearer “Listening speed” label with − / select / + controls, hint that speed applies to the whole queue, 44px touch targets, and WCAG-focused labels/descriptions.

## 1.2.9 - 2026-07-15

### Fixed

- **Favorites listing regression test** — unit and integration tests lock in hardened `loadFavoriteFileIds()` behavior (issue #3).
- **Native widget scheme on forced themes** (issue #4 follow-up) — `color-scheme` is now bound to the applied Nextcloud theme (`body[data-theme-*]`) instead of a blanket `light dark`, so select dropdowns, spinners, and other browser-drawn widgets no longer render white on a forced dark theme when the OS prefers light (and vice versa). Modals and toasts, which portal onto `<body>`, get the same binding.
- **Active sort chip contrast** — active filter chips paired `--color-primary-element-light` backgrounds with `--color-primary-element-text` ink, which is tuned for the solid primary color and became dark-on-dark (illegible) on dark themes; they now use `--color-primary-element-light-text`.
- **Stale `theme-bind.css` after upgrades** — the late-loaded theme re-binding stylesheet is now versioned (`?v=<app version>`) so browsers pick up theming fixes on upgrade instead of serving a months-old cached copy.

## 1.2.8 - 2026-07-13

### Changed

- **Nextcloud 34** — raised `max-version` to 34 for the current stable server release.

### Fixed

- **Scan memory** — library scans walk folders depth-first in batches instead of loading every audio file into memory before indexing; cursor now stores a `walkStack` for resume.
- **Concurrent scans** — only one worker can claim `RUNNING` per user via an atomic DB update; lease heartbeats prevent stale takeover mid-batch.
- **Playlist integrity** — reorder and delete run inside DB transactions so partial failures cannot leave inconsistent sort orders or orphan headers.
- **Mini player volume (mobile)** — volume icon opens an accessible popover with slider and mute on small screens; desktop keeps inline controls (WCAG 2.1 AA).
- **API error logging** — `safe()` and service catch blocks now pass the exception object (`['exception' => $e]`) to the logger instead of a `message` context key, which the Nextcloud logger's PSR-3 interpolation silently discarded. Internal errors now log the full class, message, and stack trace.
- **Favorites listing 500** — `ITags::getFavorites()` may return `false` on transient DB errors; `LibraryService` now degrades to "no favorites" instead of throwing a `TypeError` that broke `/api/tracks?favorite=1` and all views built on it.
- **SQL portability** — count queries no longer inherit `ORDER BY` on non-aggregated columns (rejected by PostgreSQL and MySQL 8 with `ONLY_FULL_GROUP_BY`); `MAX()` aggregates use `selectAlias()` so library sync revisions and playlist sort orders are read correctly; internal Doctrine `ArrayParameterType` replaced with the public `IQueryBuilder::PARAM_INT_ARRAY`.
- **Upsert races** — concurrent progress saves, listened-flag writes, queue creation, and track scanning no longer 500 on unique-constraint violations; the losing writer retries as an update.
- **Playlist integrity** — duplicate-name detection only maps genuine unique-constraint violations to a validation error (other DB errors surface as server errors); playlist items get a stable secondary sort key; `defaultSpeed` is clamped on update.
- **Favorites shuffle truncation** — the client paged past the server's 100-per-page clamp instead of silently shuffling only the first 100 favorites; removed a misleading 500-track request limit from facet browsing.
- **User-facing error messages** — machine codes like `internal_error` are translated to human-readable, localized messages in toasts; network failures get a dedicated "could not reach the server" message; fixed "1 items" pluralization on the Playlists page.
- **Dark / high-contrast theming** — theme-derived `--ac-*` tokens are re-bound on `body`, `#content[class*="app-audiocheck"]`, and `#app-content.ac-app`; `css/theme-bind.css` loads after Nextcloud theme stylesheets so backgrounds and ink stay paired on every theme (fixes light text on white backgrounds in dark mode). Added `--ac-surface` and corrected `--ac-muted-strong` mixing. Guard script `scripts/check-theme-tokens.sh` enforces token scope in CI.

## [1.2.6] — 2026-06-24

### Added

- **Global search** — shell search filters Home, Browse, Music, Audiobooks, and Playlists with debounced query sync.
- **Sleep timer** — duration, end-of-chapter, and end-of-track stops on Now playing.
- **Playback start choice** — Play all / collection actions offer start from beginning vs continue when saved progress exists.
- **Accent-insensitive search** — normalized shadow columns (`*_norm`) and migration backfill library search across web and mobile.

### Changed

- **App shell** — persistent page chrome (breadcrumb, icon header, scope strip, grouped nav hints) aligned with BudgetCheck and the mobility app across all routes.
- **Section cards** — Settings, App settings, Library, Browse, Music/Audiobooks, Playlists, and collection detail use shared `sectionCard` / `collapsibleSectionCard` layout.
- **Track lists (mobile)** — library browse rows render as bordered cards at ≤767px; collection detail tracks match the same pattern.
- **Playlist detail actions** — secondary header actions collapse into a **More actions** menu on narrow viewports; **Play** stays visible.
- **Messaging** — polite/assertive live regions and toast stack for status feedback.

### Fixed

- **Browse page** — removed duplicate inline page header after shell migration.
- **Play all** — header action only on Tracks (Music/Audiobooks) and Favorites (Browse) tabs.
- **Integration test runner** — `run-docker-tests.sh` resolves the Nextcloud root correctly from the app directory.

## [1.2.5] — 2026-06-20

### Added

- **Paginated library APIs** — collection, facet, and playlist track endpoints accept `page` and `limit` so large libraries stay responsive in the web app and mobile clients.
- **Load more in the web UI** — Browse collections/facets, Music/Audiobooks browse, and Playlists use server-side pagination with **Load more** instead of loading entire track lists at once.
- **Play now / shuffle on full lists** — playlist actions fetch all pages before queuing so **Play now** and **Shuffle play** cover the complete list (with the existing 2000-track cap).

## [1.2.4] — 2026-06-19

### Added

- **AJAX cron scan ticks** — when Nextcloud uses AJAX/webcron instead of system cron, queued library scans advance via **POST** `/api/scan/ajax-cron` (CSRF-protected) while you stay in AudioCheck (library polling and app-wide heartbeat). “Scan now” still runs an initial in-process batch; remaining batches no longer stall until a full server cron run.
- **Stale scan lock recovery** — abandoned `running` scan rows older than 10 minutes are treated as resumable so large libraries cannot deadlock after a crash.

### Changed

- **Library cron callout** — explains that scans continue while using AudioCheck on AJAX cron hosts (system cron remains recommended for large libraries).
- **AJAX scan tick rate limit** — 120 requests per minute per user on `/api/scan/ajax-cron`.
- **Mobile shell scroll model** — only `.ac-main` scrolls; the mini player stays pinned with no dead zone below it (viewport-height flex shell at all breakpoints).
- **Mini player (mobile/tablet)** — track + expand on one row, transport then seek; volume in mini player from ≥1024px only (full controls in Now Playing below that).
- **Track lists (mobile)** — two-row layout with readable title clamp, ghost secondary actions, and compact codec warning icon instead of oversized badges.

### Fixed

- **Codec compatibility warning** — replaced full-width “May not play” pills (which overlapped rows on phones) with an accessible compact icon + label; removed erroneous `text-transform: capitalize` on badges.
- **Heading and form contrast** — beat Nextcloud core faded `h2` rules; search/sort inputs use theme-safe backgrounds on every NC theme.
- **Music/Audiobooks tab chips** — selected state styling on facet browse tabs matches Browse tabs for clear section navigation.
- **Toast placement** — fallback toasts respect live mini-player height via `--ac-player-clearance`.
- **`browserPlayable` on cards** — continue-listening and recently-added cards on Home and Now Playing show the same warning as track rows when applicable.

## [1.2.3] — 2026-06-19

### Changed

- **Responsive layout (mobile-first CSS)** — refactored `css/app.css` from scattered `max-width` overrides to a mobile-first cascade with `min-width` escalations for tablet and desktop. Modals, forms, page headers, collection toolbars, library cards, now-playing, and mini-player tiers stack cleanly from 320px upward while the paired 1023/1024px navigation split preserves the sticky sidebar and desktop mini-player at ≥1024px.

## [1.2.2] — 2026-06-18

### Fixed

- **App Store screenshots** — screenshot URLs in `info.xml` are now single-line (whitespace in the URL text prevented the store from loading images).
- **MP4 podcasts missed during scan** — recursive library scans only searched `*.mp4` when no `audio/*` files were found; MP4/M4A/M4B files tagged as `video/mp4` are now always merged into scan results.

### Added

- **MP4 audio container support** — `.mp4`, `.m4a`, and `.m4b` files tagged as `video/mp4` are accepted at the file gate, indexed, and offered in the Files app (extension-filtered for `video/mp4`).

### Changed

- **App Store copy (EN + DE)** — accurate format list, clarified server-side resume, removed unverifiable WCAG certification wording; accessibility described as design goals.

## [1.2.1] — 2026-06-16

### Fixed

- **Queue destroyed on reload / app switch while playing.** When restoring a
  queue that was playing, the browser's autoplay policy rejects `audio.play()`
  with `NotAllowedError` on any fresh document (reload, returning from another
  Nextcloud app, or a deep-link landing). The player misread that benign
  rejection as a media failure, marked the track unavailable, skipped through
  the rest, and then **cleared the durable server queue** — losing it on every
  device. `loadTrack()` now distinguishes autoplay/abort rejections (keep the
  track loaded and paused, ready to resume with one tap) from genuine media
  errors. The cross-device queue is preserved and recoverable.
- **Durable queue no longer discarded on a real playback error.** A track that
  cannot be decoded in the current browser is treated as "unplayable here", not
  "deleted by the user"; the curated queue stays recoverable on reload or on
  another device. Only explicit user actions (clear queue / remove last item)
  wipe the persisted queue.

## [1.2.0] — 2026-06-15

### Added

- **App Store listing assets** — seven screenshots (`screenshots/audiocheck-screenshot-01.png` … `07.png`) covering Library, Music, Playlists, Favorites, Browse, Settings, and App settings.
- Expanded **EN + DE** store descriptions in `appinfo/info.xml` with quick-start steps, feature highlights, and accessibility notes.

### Changed

- `README.md` updated with feature list, quick start, and App Store release checklist.

## [1.1.1] — 2026-06-15

### Fixed

- **Queue lost on F5 / reload.** `setSpeed()` during bootstrap scheduled a delayed
  `persistSession()` that **wiped `sessionStorage`** before restore could finish;
  restore now starts immediately (before prefs), default speed applies only when
  nothing was restored, and empty snapshots no longer clear storage during
  bootstrap.
- **Server queue never saved on reload.** `sendBeacon` only supports POST (added
  `POST /api/queue` beacon route); queue now persists immediately on `playQueue`,
  uses `validFileId()` for string IDs, and flushes via `pagehide` / `beforeunload`.
- **Restore fallback** when playable API is slow: session snapshot still loads the
  full queue from cached track metadata.

## [1.1.0] — 2026-06-15

### Added

- **Durable, cross-device playback queue.** The full queue (all tracks of a
  multi-file audiobook), the current track, playback speed, shuffle, and repeat
  are now persisted server-side and restored after a browser reload, a new tab,
  a browser restart, or on another device — not just a same-tab reload. New
  `ac_queue` + `ac_queue_items` tables (migration `1004Date20260618120000`) and
  `GET/PUT/DELETE /api/queue`.

### Changed

- Resume position remains the single source of truth in `ac_play_state`; the
  queue only stores ordering + pointer + settings, so frequent saves stay cheap
  (items are only rewritten when the ordering actually changes; debounced PUTs).
- `sessionStorage` is now an instant same-tab cache layered on top of the
  durable server queue; restore order is local cache → server queue → single
  continue-listening track.
- Every queue mutation (reorder, remove, speed/shuffle/repeat) now persists.
- Screen-reader announcement when a queue is restored ("Restored your queue with
  N tracks where you left off").

### Security

- Queue items are authorised on read: each restored file is resolved through the
  `FileAccessService` choke point and marked unavailable (no metadata leaked) if
  the user can no longer access it. Persisted writes are bounded
  (`MAX_ITEMS = 2000`) and atomic (transactional save/clear).
- User deletion purges `ac_queue` + `ac_queue_items`; uninstall drops both tables.

## [1.0.0] — 2026-06-15

### Added

- Full audio library app for Nextcloud: scan, browse, play, playlists, progress sync
- Security-critical file access via `FileAccessService` choke point on every stream, cover, and API path
- Persistent shell with mini-player, client router, and now-playing view
- Audiobooks and music collections with search, sort, and pagination
- Playlists: create, rename, pin, reorder, add/remove tracks, build from collection
- Continue listening shelf, dashboard widget, and cross-device progress (with beacon saves)
- Files app integration: “Play in AudioCheck” and “Play folder as album”
- Deep links via `?fileId=` and `?folderId=` (playable API works before scan index)
- Browse facets: artists, authors, series, genres, folders, favorites, system tags
- System tag filter (accessible files only)
- Personal settings: default speed, resume on open, keyboard shortcut help
- App admin policy: restrict users/groups, default library folder, metadata temp cap
- EN + DE localization, WCAG 2.1 AA foundations (skip link, 44px targets, reduced motion)
- Background scan jobs, `occ audiocheck:scan`, incremental file event handling
- PHPUnit suite including Docker integration tests (file access, continue listening, upgrade repair)

### Security

- Rate limits on scan triggers, policy saves, and admin search
- Uniform 404 responses for inaccessible files (no enumeration)
- Playlist reorder validates full item-id permutation
- Uninstall drops all `ac_*` tables, config, migrations, and cover cache
- Cross-device progress: stale client writes rejected (T5.01); `clientUpdatedAt` token from server
- Metadata/cover freshness: `source_mtime` + `source_size` on `ac_file_meta` (Nextcloud etags may not change on in-place overwrites); write events force re-extract
- Integration tests: app gate (AC-TST-11), enumeration (04/08), foreign mutations (14/15), shared meta (18), metadata refresh (17), trash (06), share downgrade (07), cover 404 (09), user purge (§10.8)
- Route type gate unit test: all `{fileId}` / `{folderId}` controller params are `int` (AC-TST-05)
- User deletion purges per-user rows and GCs orphan `ac_file_meta`
- Stream conformance integration tests (200/206 headers, foreign 404 JSON)
- `browserPlayable` flag on tracks (FLAC/WMA/AIFF labelled in UI per §13.7)
- Files app actions only load for users who pass the app-use gate (§27 edge 28)
- Library scan status exposes `backgroundCron`; UI warns when system cron is disabled (§13 edge 22)
- `browserPlayable` on playlist items and continue-listening progress
- **Fix:** `StreamResponseFactory::createFromFile()` return type now includes `NotModifiedStreamResponse` (304 If-None-Match no longer fatals on PHP 8)
- Validation errors return HTTP **422** (planning §12.3 contract)
- Static **no-outbound-HTTP** gate (`scripts/check-no-outbound-http.sh`) — CI + PHPUnit
- Playlist ownership integration tests (foreign item remove, forged reorder ids — J4)
- Stream **416** integration test for invalid Range (J3 / AC-TST-16)
- **Fix:** `Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE` (correct Nextcloud constant for 416)
- **Fix:** `ApiController` JSON endpoints declare `#[NoCSRFRequired]` (fixes HTTP 412 on GET API calls)
- **Fix:** `api.js` substitutes `{fileId}` / `{type}` route params via `OC.generateUrl`
- Browse facet drill-down: `genre`, `artist`, `series`, `folder` filters on `listTracks` (fixes empty/wrong facet results)
- Artists vs authors facets filtered by `kind` (music vs audiobook)
- `ac_file_meta.series` column + tag extraction (migration `1002Date20260615140000`); re-scan populates series
- CSRF enforced on mutations only (GET keeps `#[NoCSRFRequired]` per §11.3 / UAT J1)
- Home empty state only when library is truly empty; “Nothing in progress” when library exists
- Reset progress button on Now Playing; playlist unavailable badge; modal error toasts
- Library: scan/load error feedback, supported-formats legend; Settings links to Library folders
- CSS: fixed broken `.ac-collection-toolbar` block; 320px Now Playing single-column; repeat `aria-pressed`

### Changed (post-release hardening)

- Off-canvas mobile navigation with focus management and Escape to close
- Library roots auto-disabled when folder becomes inaccessible
- `scanSubfolders` user preference wired to default scan and new library folders
