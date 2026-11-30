# Thalium iOS app: design

Status: **draft, awaiting approval.** Nothing in here is built yet.

## Intent

The web app is good but reading PDFs, and having several open at once, is
clumsy. A native Swift app, using Thalium as its API, should make reading
RPG PDFs at the table (or on the sofa) pleasant: fast to open, multiple
documents at once, and your place remembered.

## Goals

- Read PDFs well: fast open of large files, smooth scrolling, resume at the
  last page.
- Several documents open at once, switchable quickly.
- Browse by system and tag, and search, opening a search hit at its page.
- iPad is the primary device. iPhone works from the same codebase.

## Non-goals (first release)

- Art, music and maps (later tickets, after the reader works).
- Editing, uploading or managing the library from the app.
- Android, macOS or any other platform.
- Replacing the web app.

## Anti-goals

- A thin web view in a native shell. If the reader isn't PDFKit it has failed.
- Duplicating search or library logic in Swift. The server stays the single
  source of truth.

## Current state (what the repo does today)

- Laravel 13, Blade views only. `routes/api.php` is commented out in
  `bootstrap/app.php`.
- Session-cookie auth (laravel/ui), registration disabled, no Sanctum.
- Data comes from `LibrisInterface` (Elasticsearch) and `MediaItem`
  (MariaDB). Controllers (`LibrisController`, `MediaController`) shape the
  data inline for views.
- Files are linked via `Storage::disk('libris')->url(...)`. Whether those
  URLs are auth-protected and support HTTP Range is **unverified** (ticket C1).
- Production and staging are deployed from the `autopelago` repo.

## Approaches considered

1. **JSON API in the existing Laravel app, native SwiftUI client** (chosen).
   Reuses all the search and library logic. Cost: a new `/api/v1` layer and
   token auth.
2. Wrap the existing web UI (WKWebView). Cheapest, but it is exactly the
   experience being replaced, and PDF handling would stay poor.
3. Separate backend for the app. Duplicates indexing and search; rejected.

For multiple documents: an **in-app tab switcher** first (works on iPad and
iPhone), then iPad multi-window scenes as an enhancement. Chosen over
multi-window-first because it covers both devices and is simpler.

## Design

**Server (cloud sessions):** `/api/v1` JSON endpoints, token auth via
Sanctum, an OpenAPI spec as the contract, PDFs streamed with Range support
behind auth. Endpoints reuse `LibrisInterface` and `MediaItem`; no new
data stores.

**Client (Mac sessions):** SwiftUI, PDFKit for rendering. `NavigationSplitView`
on iPad (sidebar of systems, content list, reader) collapsing to a stack on
iPhone. An open-documents tab strip over the reader, with per-document page
position persisted locally. Token in Keychain.

## Calls made by me, not you (please check)

- Minimum iOS 18, to use current SwiftUI and PDFKit APIs. Lower if you have
  an older iPad.
- Sanctum personal access tokens rather than OAuth. One user-base, no third
  parties.
- API versioned under `/api/v1`.
- Client generated or hand-written from the OpenAPI spec: left to the builder.

## Left to the builder

Pagination parameter names, error shapes, caching headers, Swift package
structure, and download/offline storage details (ticket M6).

## Tickets

See `docs/superpowers/tickets/2026-11-30-ios-app-tickets.md`.
