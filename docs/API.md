# AudioCheck REST API

Version 1.3.19 added the local-first "Part II" endpoints: archived collections,
bookmarks, playlist sharing, collaborator search, and opt-in continuity sync,
plus new parameters on existing endpoints. This document covers the additions;
the core library/progress/queue endpoints are unchanged.

Base URL: `/apps/audiocheck` — all endpoints require an authenticated session
(or app-password/basic auth with the `OCS-APIRequest` header). Mutations require
the session request token unless token authentication is used. All payloads are
JSON; all responses have the shape `{ "ok": true, ... }` on success and
`{ "ok": false, "error": "...", "error_code": "...", "fields": {...} }` on
validation failures.

All endpoints are rate-limited (per user, per bucket) and enforce the app's
access policy. Every uid-typed input is validated server-side; foreign or
missing resources collapse to the same 404.

## Archived collections

| Method | Path | Body / params | Result |
|---|---|---|---|
| GET | `/api/archived` | `page`, `limit` | `{ items: [collection…], total, page, limit }` |
| POST | `/api/archived` | `{ collectionKey }` | `{ archived: { key, archivedAt } }` |
| POST | `/api/archived/restore` | `{ collectionKey }` | `{ restored: key }` |

`collectionKey` is the opaque collection identity returned in `collection.key`
(album + album artist + kind, base64url). Archiving hides the collection from
listings; downloads, playlist membership and play state are untouched. Archived
rows are idempotent — archiving twice returns the existing row.

`GET /api/tracks`, `/api/tracks/ids`, `/api/collections` and `/api/facets/{type}`
accept `archived` = `exclude` (default) | `only` | `include`.

## Bookmarks

| Method | Path | Body / params | Result |
|---|---|---|---|
| GET | `/api/bookmarks` | `page`, `limit`, optional `fileId`, `kind` | `{ items: [bookmark…], total, page, limit }` |
| POST | `/api/bookmarks` | `{ clientUuid, fileId, positionMs, note? }` | `{ bookmark }` |
| PUT | `/api/bookmarks/{id}` | `{ note?, positionMs? }` | `{ bookmark }` |
| DELETE | `/api/bookmarks/{id}` | — | `{}` |

`clientUuid` is a client-generated UUID — it is the idempotent upsert key on
`(user, client_uuid)`: retrying a create returns the existing bookmark instead
of duplicating. `note` is limited to 1,000 characters. `kind` = `manual` |
`auto` (auto entries are pruned at 50 per track; manual never is).

## Playlist sharing

| Method | Path | Body / params | Result |
|---|---|---|---|
| GET | `/api/playlists/{id}/shares` | `limit`, `offset` | `{ shares, total }` |
| POST | `/api/playlists/{id}/shares` | `{ shareType, shareWith, permission }` | `{ share }` |
| PUT | `/api/playlists/{id}/shares/{shareId}` | `{ permission }` | `{ share }` |
| DELETE | `/api/playlists/{id}/shares/{shareId}` | — | `{}` |
| GET | `/api/shared-with-me` | — | `{ playlists }` |
| GET | `/api/collaborators` | `q` | `{ results, hasMore }` |

`shareType` = `user` | `group`; `shareWith` is a uid or gid validated against
the platform directory; `permission` = `1` (read) | `2` (edit). The owner keeps
full permission (`3`). Only the owner manages shares — edit recipients cannot
re-share. `/api/collaborators` proxies the platform collaborator search
(users + groups only) so sharee-enumeration policy applies; entries are
`{ label, value: { shareType, shareWith } }`.

## Continuity (opt-in device sync)

Disabled by default (`continuityEnabled` pref, personal settings). When off,
the sync PUTs return 403 and no rows are stored; `GET` returns the snapshot
with `enabled: false`; `DELETE` stays reachable so opt-out can erase data.

| Method | Path | Body | Result |
|---|---|---|---|
| GET | `/api/continuity` | — | snapshot `{ enabled, serverTime, progress, playlists, bookmarks }` |
| PUT | `/api/continuity/progress` | `{ entries: [{ fileId|fingerprint, positionMs, updatedAt, … }] }` | `{ progress: [applied rows] }` |
| PUT | `/api/continuity/playlists` | `{ playlists: [{ clientUuid, name, items, updatedAt, deletedAt? }] }` | `{ playlists }` |
| PUT | `/api/continuity/bookmarks` | `{ bookmarks: [{ clientUuid, fingerprint, positionMs, note, updatedAt, deletedAt? }] }` | `{ bookmarks }` |
| DELETE | `/api/continuity/playlists/{clientUuid}` | — | `{}` |
| DELETE | `/api/continuity` | — | purges all continuity rows for the user |

Sync is last-write-wins per entity with tombstones (`deletedAt` beats
`updatedAt`). Playlist/bookmark items reference content by `fingerprint`
(content hash) or `fileId`; fingerprint rows never resolve to another user's
files. Payload sizes are capped; entries over the budget are rejected with 422.

## Preferences (additions)

`GET /api/prefs` additionally returns: `defaultTrackSort`,
`defaultCollectionSort`, `continuityEnabled`, `instanceFingerprint`,
`instanceName`, and the `features` flag map. `PUT /api/prefs` accepts the
allowlisted keys only — `defaultTrackSort` accepts the `track` (book order:
disc → track → natural title) value in addition to the existing sort roster.

## Collections & tracks (additions)

- `GET /api/collections` accepts `series=<name>` — only collections containing
  tracks tagged with that series are returned; counts reflect matching tracks.
- `GET /api/tracks` and `/api/tracks/ids` accept `sort=track` — book order by
  disc number, track number (unset sorts last within a disc), natural title,
  file id tiebreak.

## Errors

- `400` malformed body; `422` validation failure with a `fields` map naming the
  offending inputs; `404` missing *or* foreign resource (uniform — no existence
  oracle); `429` rate limited; `403` continuity disabled.
