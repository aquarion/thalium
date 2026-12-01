# How library files are served (C1)

Decision record for the `/api/v1` iOS API. Tasks 4, 6 and 8 of
`docs/superpowers/plans/2026-11-30-ios-api.md` follow it.

## Decision

Files are served by nginx, not by Laravel. nginx is fast, supports HTTP Range
and holds no PHP workers. The API returns file URLs only and never streams
file bytes.

nginx forwards request headers to the auth subrequest by default. A client
that sends `Authorization: Bearer <token>` therefore reaches
`/auth/checkLogin` with that header. The fix is entirely in this repo: make
`checkLogin` accept a Sanctum token, and do not start a session for token
requests.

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

- Disk URLs, `config/filesystems.php`: `libris` has `url` =
  `APP_URL/_libris` (lines 8-12), `maps` has `APP_URL/_maps` (lines 15-19) and
  `thumbnails` has `APP_URL/_thumbnails` (lines 22-26). The thumbnails root is
  `storage_path('app/thumbnails')` (line 24), matching the nginx alias.
- URL building, `app/Models/MediaItem.php`, `url()` (lines 66-75): it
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

Why a bearer token should reach Laravel: neither block sets
`proxy_pass_request_headers off` or touches `Authorization`, so nginx's
default of forwarding the client's request headers applies. This is still to
be proven on staging (see Risks).

## Risks

1. Header forwarding is inferred from nginx defaults, not observed. It must
   be proven on staging (plan Task 6, step 7): a request with a valid token
   and a `Range` header should return `206`, and without the token `401`. If
   a valid token gets 401, nginx is not forwarding `Authorization`. The fix is
   `proxy_pass_request_headers on;` or an explicit
   `proxy_set_header Authorization $http_authorization;` in the `/_authcheck`
   block, in the `autopelago` repo.
2. Every Range chunk costs one auth subrequest, and with no keepalive each is
   a fresh HTTPS call to the app. Measure the open time for a large PDF in
   the iOS app (M4).

## Staging acceptance

Run by the repo owner after deploy (cannot run in CI). With `$T` a token from `POST /api/v1/login`:

```sh
curl -sI -H "Authorization: Bearer $T" -H "Range: bytes=0-99" "https://<staging>/_libris/<url-encoded path>"
```

Expected: `206` with a `Content-Range` header. The same request without the token returns `401`.

If it returns `401` with a valid token, nginx is not forwarding `Authorization` to the auth subrequest. The fix
is `proxy_pass_request_headers on;` (or an explicit `proxy_set_header Authorization $http_authorization;`) in
the `/_authcheck` block, in the `autopelago` repo.

Record the result here:

- Result: _not yet run_
