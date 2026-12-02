# How library files are served

Decision record for the `/api/v1` iOS API. The file-URL, token-aware auth check and
media tasks of `docs/superpowers/plans/2026-11-30-ios-api.md` follow it.

## Decision

Files are served by nginx, not by Laravel. nginx is fast, supports HTTP Range
and holds no PHP workers. The API returns file URLs only and never streams
file bytes.

nginx forwards request headers to the auth subrequest by default. A client
that sends `Authorization: Bearer <token>` therefore reaches
`/auth/checkLogin` with that header. The app-side fix is entirely in this repo:
`checkLogin` accepts a Sanctum token, and no session is started for token
requests. The nginx fallback described under Risks lives in the separate
`autopelago` repo.

## Evidence

### Owner-supplied (nginx; not verifiable from this repo)

The owner confirmed that files are served statically by nginx, so HTTP Range
is supported. The vhost snippet is
`roles/firth_laravel_app/templates/vhosts/snippets/thalium.conf.j2` in the
`autopelago` repo, which was not readable when this was written. The owner
pasted the `/_libris/` and `/_authcheck` blocks, which are quoted verbatim in
the "nginx config" section below. The facts below are as supplied; the
`/_maps/` and `/_thumbnails/` locations are summarised, not quoted.

- `/_libris/` aliases `{{ laravel_apps_rpg_library_root }}/Systems/`.
- `/_maps/` aliases `{{ laravel_apps_rpg_library_root }}/Maps/`.
- `/_thumbnails/` aliases the app's `storage/app/thumbnails/`.
- All three locations use `gzip_static on;` and `auth_request /_authcheck;`.
- `/_authcheck` is `internal`. It proxies to
  `https://<server_name>/auth/checkLogin` with `proxy_pass_request_body off`,
  `Content-Length ""` and `X-Original-URI` set.
- It has no `proxy_pass_request_headers off` and no `Authorization`
  override, so the client's headers are forwarded by nginx's default.
- It has no keepalive, so each file request makes a fresh HTTPS call back to
  the app.

### Cross-checked in this repo

- Disk URLs, `config/filesystems.php`: the `libris` disk has `url` =
  `APP_URL/_libris`, `maps` has `APP_URL/_maps` and `thumbnails` has
  `APP_URL/_thumbnails`. The thumbnails root is
  `storage_path('app/thumbnails')`, matching the nginx alias.
- URL building, `MediaItem::url()` in `app/Models/MediaItem.php`: it
  rawurlencodes each path segment and appends them to the configured disk
  `url`, so API file URLs resolve to the nginx locations above.
- Auth check, `app/Http/Controllers/Auth/CheckLoginController.php`,
  `checkLogin()`: it returns `'Yes'` for a web session or a valid Sanctum
  token, otherwise `abort(401)`.
- Route: `GET /auth/checkLogin` is registered in the `then:` closure of
  `withRouting` in `bootstrap/app.php`, outside the `web` group, with only
  `EncryptCookies` and `StartSessionUnlessBearer`. A bearer request therefore
  starts no session and sets no cookie. Sanctum does write `last_used_at` on
  the token row, so each file request costs one UPDATE (to be measured when the
  iOS reader exists). A request carrying a session cookie plus an invalid
  bearer token gets 401: the bearer branch wins and no session is started.

## nginx config (owner-supplied, from the autopelago repo)

The directives are quoted as the owner pasted them; the `location ... {` wrapper
lines and closing braces were added by us around them. From
`roles/firth_laravel_app/templates/vhosts/snippets/thalium.conf.j2`:

```nginx
location /_libris/ {
    alias {{ laravel_apps_rpg_library_root }}/Systems/;
    gzip_static on;
    auth_request /_authcheck;
}
```

```nginx
location /_authcheck {
    internal;
    proxy_pass https://{{ fla_ctx.server_name }}/auth/checkLogin;
    proxy_pass_request_body off;
    proxy_set_header Content-Length "";
    proxy_set_header X-Original-URI $request_uri;
}
```

`/_maps/` and `/_thumbnails/` use the same shape as `/_libris/`: only the
alias differs, and each has `gzip_static on;` and `auth_request /_authcheck;`.

Why a bearer token reaches Laravel: neither block sets
`proxy_pass_request_headers off` or touches `Authorization`, so nginx's
default of forwarding the client's request headers applies. This was
confirmed on staging on 2026-12-01 (see "Staging acceptance").

## Thumbnail hosts

The index stores a document's thumbnail as a bare file name (`<md5>.png`), and `LibrisService::getDocThumbnail()`
resolves it to a URL on the current `thumbnails` disk when it is read. Older index entries hold the indexing host's
absolute `/_thumbnails/` URL (so an index copied from production carried the production host); these are resolved the
same way, onto the current host. Because the resolution is in one place, the web pages and the API both get
current-host URLs, and no reindex is needed. A document with no stored thumbnail has one generated and stored on its
first request. A legacy absolute value is not rewritten by a normal read: it is resolved on the fly each time, and
only `libris:thumbnails --regen-all` rewrites it to the bare name in the index. If a thumbnail cannot be generated
(corrupt file, no parser, unwritable disk) the document is still listed, with a null thumbnail and a logged warning;
a failure to record a regenerated thumbnail in the index is logged and does not fail the request.

## Risks

1. Header forwarding was inferred from nginx defaults and has since been
   confirmed on staging for `/_libris/` (see "Staging acceptance"). `/_maps/`
   and `/_thumbnails/` use the same `auth_request` gate but were not tested
   separately. If a valid token ever gets 401 on a file URL, nginx is not
   forwarding `Authorization`. The fix is `proxy_pass_request_headers on;` or an
   explicit `proxy_set_header Authorization $http_authorization;` in the
   `/_authcheck` block, in the `autopelago` repo.
2. Every Range chunk costs one auth subrequest, and with no keepalive each is
   a fresh HTTPS call to the app. Measure the open time for a large PDF in
   the iOS app (the media-reader milestone of the plan).

## Staging acceptance

This check runs against a deployed environment, so it cannot run in CI. With `$T` a token from `POST /api/v1/login`:

```sh
curl -sI -H "Authorization: Bearer $T" -H "Range: bytes=0-99" "https://<staging>/_libris/<url-encoded path>"
```

Expected: `206` with a `Content-Range` header. The same request without the token returns `401`.

If it returns `401` with a valid token, nginx is not forwarding `Authorization` to the auth subrequest. The fix
is `proxy_pass_request_headers on;` (or an explicit `proxy_set_header Authorization $http_authorization;`) in
the `/_authcheck` block, in the `autopelago` repo.

**Result (staging, 2026-12-01): passed.** With a bearer token, a `Range: bytes=0-99` request for a
`/_libris/` PDF (46,812,460 bytes) returned `206 Partial Content` with `Content-Range: bytes 0-99/46812460`
and `Content-Length: 100`, along with `ETag` and `Last-Modified`. The same request without the token
returned `401`. Only `/_libris/` was exercised.
