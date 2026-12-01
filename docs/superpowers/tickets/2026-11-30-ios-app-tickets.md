# iOS app: tickets

Design: `docs/superpowers/specs/2026-11-30-ios-app-design.md`.
**C** = cloud session (Laravel). **M** = Mac session (Xcode needed).

Order: C1 → C2 → (C3, C4, C5, C6 in any order, each after C2). M1 can start
immediately. M2 needs C2/C3, M3 needs C4/C6, M4 needs C5, M5 needs M4.

---

## C1. Check how PDFs and media are served (cloud)

Find out whether `Storage::disk('libris')->url()` URLs are auth-protected and
support HTTP Range requests, in local, staging and production configs
(`config/filesystems.php`, `docker/`, and note what lives in `autopelago`).
**Done when:** a short written finding in this directory, with a
recommendation for C5 (stream via a Laravel route vs. signed URLs).

## C2. API contract: OpenAPI spec (cloud)

`docs/api/openapi.yaml` covering every endpoint in C3 to C7: paths,
paging, auth header, error shape. **Done when:** it validates, and the Mac
side can generate or hand-write models from it.

## C3. Token auth with Sanctum (cloud)

Login (email + password → token), logout (revoke), `GET /api/v1/me`.
Web login unchanged. Registration stays off. **Done when:** feature tests
pass for good login, bad login, revoked token, and unauthenticated 401.

## C4. Library endpoints (cloud)

Systems list (including media-only systems, as `LibrisController::home`
does), documents by system with tag filter and paging, tag list.
**Done when:** tests against a mocked `LibrisInterface` match the web output.

## C5. Document endpoints (cloud)

Document metadata and authenticated PDF streaming with Range support (per
C1). **Done when:** a Range request returns 206 with the right bytes, and an
unauthenticated one returns 401.

## C6. Search endpoint (cloud)

JSON hits with title, system, tags, page number and snippet; filters for
system, document and tag as in `LibrisController::search`. **Done when:**
each hit carries what the app needs to open the PDF at that page.

## C7. Media endpoints (cloud, later)

Art, music and maps by system, and the root maps index. Streaming for audio
with Range. **Done when:** matches `MediaController` behaviour.

---

## M1. Xcode project skeleton (Mac)

SwiftUI app, iPad + iPhone, minimum iOS 18, bundle ID, signing, folder
structure, a settings screen for the server URL. **Done when:** it builds and
runs on a simulator and on your iPad.

## M2. API client, Keychain token, login (Mac)

Needs C2, C3. **Done when:** you can log in against local Sail or staging and
the token survives relaunch.

## M3. Library browse and search (Mac)

Needs C4, C6. Split view on iPad, stack on iPhone. **Done when:** browse by
system and tag, search, and results list on both devices.

## M4. PDF reader (Mac)

Needs C5. PDFKit, streaming open, restore last page, open from a search hit at
its page. **Done when:** a large PDF opens quickly and resumes where you left it.

## M5. Multiple documents open (Mac)

Needs M4. Tab strip of open documents with per-document position, quick
switcher. Then iPad multi-window as a follow-up. **Done when:** three PDFs
can be open and switched without losing place.

## M6. Offline downloads and cache (Mac, optional)

Download a PDF for offline reading, manage storage. **Done when:** a
downloaded PDF opens in airplane mode.

## M7. Art and music (Mac, later)

Needs C7. Image viewer, audio with background playback.

## M8. Device testing and TestFlight (Mac)

Real-device pass on iPad and iPhone, then TestFlight.
