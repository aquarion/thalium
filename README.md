# Thalium

Thalium is a thing for making my RPG PDFs searchable.

# Making it go

## Local development (Laravel Sail)

```sh
cp .env.example .env            # sets Sail hostnames for mariadb/redis/elasticsearch/mailpit
composer install                # needs vendor/ so Sail can build its image
vendor/bin/sail build           # first run only (builds the PHP 8.4 + Java/PDFBox image)
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail artisan test
```

The stack is `compose.yaml`: app, MariaDB, Redis, Elasticsearch, Mailpit. The app
container also runs the Vite dev server (port 5173), installing `node_modules`
on first start. Set
`HOST_PDF_LIBRARY` in `.env` to mount a PDF library at `/mnt/rpg`. Production
and staging are deployed from the `autopelago` repo, not from this checkout.

# Media gallery (art & music)

Images and audio files in the library sit beside the PDFs, in the same
`System/tag/.../file` layout: the first directory is the system, every
directory below it is a tag. Each system gets `Documents | Art | Music` tabs.

- Art: jpg, jpeg, png, webp, gif. Music: mp3, flac, ogg, m4a, wav.
- Files directly in the library root, and anything in a dot-directory
  (such as `.thalium/`), are ignored.
- `artisan libris:update_media` (hourly via the scheduler) adds new files,
  refreshes changed ones and removes rows for deleted ones. It takes
  `--foreground` and `--start=<dir>` like `libris:update`, which does everything
  `update_media` does: it picks up new media and prunes deleted files too.
- Media is cached in the `media_items` table and never goes into Elasticsearch.

## Maps

Images and PDFs inside a directory named `Maps` (any case, below the system
directory) are maps: they show in the system's **Maps** tab instead of Art or
Documents, and PDFs among them are not indexed in Elasticsearch. The
`RPG/Maps` tree beside `Systems` is a second source: mount it with
`HOST_MAPS_LIBRARY` and set `MAPS_LIBRARY` (left unset, it is skipped). Its first
directory is a *collection*; if that is a system's name its maps join that
system's Maps tab, otherwise they appear only on the root **Maps** page.

`artisan libris:update_media` (hourly) walks both trees. After deploying, its
first run reclassifies Art rows that sit under `Maps` folders and removes
their PDFs from Elasticsearch, so Documents counts drop to match.

## Scan queue

`libris:update` (daily) and `libris:update_media` (hourly) queue `ScanDirectory` and
`ScanFile` jobs on Horizon's `default` queue. Both jobs are unique: a file or
directory that is already waiting is not queued again, for up to 24 hours. A
`ScanFile` that can't get a slot in its Redis funnel is released and retried, up to
10 attempts. One that throws, or runs past Horizon's timeout, fails at once.

To empty the queue, use `libris:clear_queue`, not `horizon:clear`. A unique job's
lock is only freed when the job finishes or fails, so `horizon:clear` leaves the
locks of the jobs it deletes, and those files and directories are skipped, without
a message, for up to 24 hours. `libris:clear_queue` frees each job's lock, then
clears the queue (waiting, delayed and reserved jobs):

```sh
php artisan libris:clear_queue --force
php artisan libris:update
```

`libris:update` also does everything `libris:update_media` does. The clear removes
every job on `default`, so check nothing else is queued there first.

Run this once after deploying the change that made the jobs unique (aquarion/thalium
issue 1435): jobs queued before it carry a 24-hour expiry fixed when they were
queued, and many are duplicates. A job lost without finishing (a Redis flush, a
worker killed mid-job) also keeps its lock, and nothing frees it but time: that file
is not queued again for up to 24 hours.

### Worker telemetry

With OpenTelemetry on, `App\Support\WorkerTelemetry` reports how jobs and workers
end, so memory trouble shows up in SigNoz (service `thalium`):

- Each job's `process queues:default` span has `process.memory.peak` (bytes). A job
  that peaks at 80% or more of PHP's `memory_limit` logs a `[Worker] … peaked at`
  warning.
- Logs written during a job carry `job.name` and `job.id` in their context. That
  includes Laravel's error for a fatal "Allowed memory size exhausted".
- A job that dies of a fatal error or a timeout has its span ended with an error
  status, instead of the span being lost with the process.
- A worker that stops for Horizon's memory limit logs a `[Worker] Stopping` warning,
  and a timeout logs `[Worker] … timed out`.

The worker container being killed outright (out of memory in Docker or the kernel)
can't be reported from inside. That needs container metrics from the collector.

## API

A token-authenticated JSON API lives under `/api/v1` for the native iOS app.
`POST /api/v1/login` (email, password, `device_name`) returns a bearer token; send
it as `Authorization: Bearer <token>` on every other request. The contract is
`docs/api/openapi.yaml`. Library files are not served by the API: nginx serves
them at the `file_url`/`url` addresses in the responses, and the same bearer
token opens them (nginx asks `/auth/checkLogin`, which accepts a session or a
Sanctum token; verified on staging, see `docs/api/library-file-serving.md`).

Tokens expire after 90 days (`SANCTUM_TOKEN_EXPIRATION`, in minutes; `0` or `never`
disables expiry, and any other invalid value falls back to the 90-day default); login
returns the token's `expires_at`. `POST /api/v1/token/refresh` swaps a token for a new one with a
fresh lifetime (the old one keeps working for 5 more minutes). Expired tokens get a JSON
`401` on the API and a `401` on library files (nginx's `auth_request` sends its own 401
response; the JSON body only comes from API routes). A web password reset revokes all of
that user's tokens. Expired tokens are pruned daily by the scheduler.

Accepted property: a holder of a valid token can refresh it indefinitely while it stays
valid. The only revocation tools today are logging out the current token and a web password
reset (sessions management is tracked in aquarion/thalium issue 1419).

## Universal Links

The native iOS app opens web URLs (Universal Links) and autofills the login
password (shared web credentials) through Apple's association file, served at
`GET /.well-known/apple-app-site-association`. It is public (no auth, no
session, no cookie, no redirect), returns `application/json`, and is built
from two environment variables, which each host (staging and production) needs
set to its own values:

- `APPLE_TEAM_ID`: the 10-character Apple Team ID (capitals and digits).
- `APPLE_APP_BUNDLE_IDS`: comma-separated bundle IDs, e.g. `com.example.thalium`.

If either is missing or invalid the route returns 404 rather than a broken
file (an invalid bundle ID is skipped and logged as a warning). The paths that
open in the app are listed in `config/applinks.php`: `/document`, `/system/*`
and `/search`; the API, login, auth and file-serving prefixes are excluded.

After deploying, check it:

```sh
curl -si https://<host>/.well-known/apple-app-site-association
```

It should show `200` and `Content-Type: application/json`. Apple's CDN view,
which is what iOS actually reads, is
`https://app-site-association.cdn-apple.com/a/v1/<host>`.

The app needs the Associated Domains entitlement with `applinks:<host>` and
`webcredentials:<host>`.

To verify: if nginx blocks dot-paths or `/.well-known/`, the vhost in the
autopelago repo may need a location that passes
`/.well-known/apple-app-site-association` to the app.
