# Vulpload

A small self-hosted file upload service: upload images and videos by secret key (ShareX-style), organise them in
folders, and share a folder through a secret link with a gallery page, zip download and range-capable video playback.

- **Backend:** Laravel 13 on PHP 8.4+, PostgreSQL, Valkey/Redis (sessions and cache), Intervention Image, ffmpeg (video thumbnails)
- **Auth:** password (+ optional TOTP two-factor) or passkeys (WebAuthn, via `laravel/passkeys`); a passkey sign-in replaces the two-factor code
- **Frontend:** Vue 3 + [bootstrap-vue-next](https://bootstrap-vue-next.github.io/bootstrap-vue-next/) + TypeScript, built with Vite. Primary color `#6181b8`.
- **API docs:** `/docs/api` (OpenAPI, also committed as `api.json`)

## Upload API

| Method | Path | |
|---|---|---|
| `POST` | `/api/upload` | `upload_key` (root key) + `file`, optional `domain` (host of a verified custom domain; without it the file is served from the domain the request was sent to) |
| `POST` | `/api/upload/{key}` | `file`; the key is the account's root key or a folder's key (the file lands in that folder) |
| `DELETE` | `/api/upload/{deleteKey}` | The `delete_url` from the upload response; no other auth |

Throttled to 400 requests/minute. These paths and the file URLs (`https://<domain>/{name}.{ext}`, `.jpg`, `p.png`) are stable.

## Domains

| Host | Serves |
|---|---|
| the `APP_URL` host | sign-in, dashboard, account and passkeys, `/health`. **Not** a domain for files or share links: there is no default domain |
| a custom domain (one hostname, e.g. `i.example.com` or `files.example.com`) | the uploaded files, the `/s/*` share pages and `/api/upload*`, all on that one name |

A domain is **one hostname**, any subdomain: it is the only name that has to point at this instance, the apex of the
site is not needed (and nothing is derived from it, there is no automatic `i.` name). Sign-in is offered on the `APP_URL`
host only; everywhere else anything except files, share links, the upload API, `/health` and the domain check answers 404.
Only the `APP_URL` host and verified custom domains (and their aliases, below) are accepted in the `Host` header. Any other `Host` gets a plain HTTP 400, answered before anything is routed or rendered.

### Custom domains

Admins add custom domains on the **Domains** page; there is no configuration for them. **An upload needs a verified
domain** (there is no instance-wide default one), taken from, in this order: the folder it goes into (its *Domain* setting), the
`domain` parameter of `POST /api/upload`, the domain the request was sent to, or the account's **default domain**
(chosen on the Account page; it is what an upload to the `APP_URL` host without a `domain` uses). Without any of them the upload is
refused with HTTP 422 (the dashboard shows the same message), so no file ever gets a URL on a host that serves no files.
The root of the dashboard has no domain, so files are uploaded into folders that have one.

**A file is served from one domain only.** nginx does not hand out the uploads folder by itself: every `/{name}.{ext}` request
goes to the application, which answers it (with `X-Accel-Redirect`, so nginx still does the sending) only on the host of the
domain the file belongs to (or an alias of it), and with 404 on any other. That domain is, in this order: the domain of the
folder the file is in, the domain it was uploaded to (or moved to, see below), the account's default domain. A shared folder's
page (`/s/<token>`) and its files follow the same rule, using the folder's domain, else its owner's default. Files that are in the
uploads folder but that no upload owns (put there by hand) stay available on every host as before. Uploads from before domains
existed that have no domain, with no account default set, are still answered on the `APP_URL` host.
Files can be **moved** to another verified domain from the uploads page (select files, choose the domain, *Move*; "Account default" lets
them follow the default again). Their URLs change and the old ones stop working (and are purged from Cloudflare when the domain they
leave has credentials); a file in a folder that has a domain follows the folder, so change the folder's domain instead.

A domain is **verified** when its hostname answers a request for
`/.well-known/vulpload-verification.txt` with the domain's own token. That is an HTTP round trip through the real path
(public DNS, any proxy in front such as Cloudflare, the web server), so it works wherever the domain really reaches this
instance, whether by CNAME, A/AAAA records or a proxy. The request is made over plain http first (a certificate for a new
domain can only be issued once the domain is known) and may be redirected to https on the same host, never to another
one; names that resolve to private or reserved addresses are not contacted. Use the *Check* button after changing the
records. The token is replaced by a new random one at the start of **every** check and probe, and each request carries
`no-cache` headers and a query no earlier request used, while the instance answers with `no-store`; so an answer left in a
CDN, proxy or browser holds an old token and can never verify anything (and is reported as coming from a cache when it says
so). Checks of one domain run one at a time. A failing recheck shows what is wrong but does **not** withdraw an earlier verification (every URL built from the
domain would flip on a transient failure); remove the domain to end it. A domain used by folders or files cannot be removed.

**Monitoring.** Every hour (`php artisan domains:reverify`, scheduled) each verified domain is probed again. After 3
consecutive failed probes (`vulpload.domain_failure_threshold`) the domain is flagged **misconfigured**: new uploads to
it are refused (HTTP 422 with the reason; existing share links and files keep working), the Domains page and the folder
picker show it, and the person who added the domain (every admin, if they are gone or the domain was carried over from
an earlier deployment) gets one e-mail for the outage. A passing probe, or a passing manual check, clears the flag and
re-arms the e-mail for the next outage. A probe that could not run at all counts neither way. Mail uses the usual
`MAIL_*` settings.

`docker/nginx.conf` is a single server for every host: an uploaded file wins, then the application's static files, then PHP,
so the same hostname serves files, share pages, the API and the verification file. A proxy or Ingress that routes by path
must send all of them to this instance.

**Aliases.** A domain can carry aliases, older names that are still answered (trusted, and mapped to the domain for the upload
API and delete URLs) but never generated: the domains migration turns every domain of the earlier two-name model
(`example.com`, files on `i.example.com`) into its files host `i.example.com` with `example.com` as an alias, so file URLs,
old API URLs and delete URLs keep working while the apex no longer has to point here. Old share links on the alias are best
redirected by whatever serves that name to the same path on the domain (`/s/*` -> `https://i.example.com/s/*`).

### Upgrading from `PRIMARY_DOMAIN` / `SECONDARY_DOMAIN`

Earlier versions took the domains from those variables and flagged uploads and folders as primary or secondary. The
domains migration reads the two variables **once** (keep them set when you deploy it) and carries the flags over: rows
that were secondary move to the secondary domain, the others to the primary one, both created as verified domains (which the aliases migration then turns into their files hosts, `i.<name>`, with the old name as an alias). A
domain equal to the `APP_URL` host gets no row (the dashboard host serves no files any more), so rows that were on it end up
without a domain: give their folders one before uploading again. The variables can be removed afterwards. Rolling
the migration back restores the flag for rows on the secondary domain.

### Cloudflare cache purge

Behind Cloudflare, a deleted image would otherwise be served from the edge until its cached copy expires (shared caches
are bounded to an hour, `s-maxage=3600`). When a domain has a Cloudflare **zone ID** and **API token**, deleting an upload
(dashboard, delete URL, or a whole folder) also purges its URLs from Cloudflare's cache. Set them per domain on the
**Domains** page (token encrypted at rest, never shown again; a blank token field keeps the saved one) and press
*Test purge* to check them.

- The token needs **Zone → Cache Purge → Purge** on the zone that contains the domain's hostname; the zone ID is on the zone's
  Overview page. A domain without both is simply not purged.
- Per upload the original, the JPEG copy and the thumbnail are purged, each as `https://` and `http://`
  (Cloudflare caches by full URL): 6 URLs, sent in batches of 30 (`CloudflareClient::MAX_FILES`), grouped per domain.
- It runs from the queue, drained by the scheduler (so it needs the scheduler, and `QUEUE_CONNECTION=database`; with `sync`
  it runs inside the request, and failures are only reported). Deleting an image never fails or waits because of Cloudflare:
  a failed purge is retried with growing pauses (up to 8 attempts over about 8 hours), a rate limit waits as long as
  Cloudflare asks, and a request Cloudflare rejects (wrong token or zone) is not retried; its reason shows on the Domains
  page. Failed jobs are kept for a week (`php artisan queue:failed`).

### TLS

`docker/Caddyfile` is a Caddy configuration that obtains certificates on demand, but only for names the app says it
serves (`GET /internal/domain-check?domain=<name>` answers 200 for the default domain and every custom domain an admin
added, verified or not, with its aliases: the HTTP check of a new domain may need the https certificate first). `docker/compose.example.yml` is a complete single-host setup around it. Without Caddy, any proxy
that forwards the original `Host` header to the `web` container works; it then has to get certificates by itself.

## Configuration

| Variable | Default | |
|---|---|---|
| `APP_URL`, `APP_KEY` | | Public URL and encryption key. **Do not lose the key**: share tokens and 2FA secrets are encrypted with it. Its host is the default domain and the only one that offers sign-in; passkeys are bound to it. Custom domains are managed in the app, not here |
| `SESSION_DOMAIN` | `null` | normally leave it; the session only matters on the `APP_URL` host |
| `IMAGE_SCHEME` | `https` | scheme of the file and share URLs |
| `REGISTRATION_ENABLED` | `false` | otherwise only the very first account can register (it becomes admin) |
| `PASSKEYS_USER_HANDLE_SECRET` | `APP_KEY` | set it explicitly if you ever rotate `APP_KEY`, so existing passkeys keep working |
| `UPLOAD_QUOTA_BYTES` | 500 MB | per account |
| `UPLOAD_MAX_FILE_KB` | PHP's limit | per file, can only lower PHP's `upload_max_filesize`/`post_max_size` |
| `FFMPEG_BINARY` | `ffmpeg` | for video thumbnails |
| `UPLOADS_PATH` | `storage/app/uploads` | the uploads directory |
| `DB_*`, `REDIS_*`, `MAIL_*` | | see `.env.example` |

Body size limits: nginx `client_max_body_size` must be at least PHP's `post_max_size` (both 104M in the images).

## Volumes

Mount one volume at `/var/www/html/storage/app/uploads` in **both** the `fpm` (read-write) and `web` (read-only is
enough) containers. Files live flat in it (`{name}.{ext}`, `{name}.jpg`, `{name}p.png`). Nothing else needs persistence.

## Images

`ghcr.io/wentthefox/vulpload-fpm` and `ghcr.io/wentthefox/vulpload-web` (multi-arch), built by `.github/workflows/images.yml`
from `docker/Dockerfile`. Run both in the same pod/network namespace (nginx talks to `127.0.0.1:9000`). `GET /health` returns 200.
No dedicated queue worker is needed, but the scheduler is: it re-probes every verified custom domain hourly (`domains:reverify`, see below) and drains the database queue every minute (`queue:work --stop-when-empty`). Run `php artisan schedule:work` in a second container of the same image, or call `php artisan schedule:run` from cron every minute. With `QUEUE_CONNECTION=sync` queued work runs inside the request instead.

## Commands

```
php artisan upload:recalculate       # recompute stored sizes from the files on disk
php artisan upload:video-previews    # thumbnails for videos that have none (--force to redo)
php artisan vulpload:import          # import from an earlier deployment, see below
```

## Importing from an earlier deployment

`vulpload:import` reads accounts, folders, upload keys and upload records from another database (read-only) and
keeps every id, key and file name, so image URLs, share links and the API keep working. Share tokens and 2FA secrets
are decrypted with the old `APP_KEY` and encrypted again with this one.

1. If the source used a secondary domain, `--secondary-domain=<host>` makes its files host `i.<host>` a verified domain here (with `<host>` as an alias), and its folders and files are assigned to it. Configure the source: `IMPORT_DB_HOST`, `IMPORT_DB_PORT`, `IMPORT_DB_DATABASE`, `IMPORT_DB_USERNAME`, `IMPORT_DB_PASSWORD`, and `IMPORT_OLD_APP_KEY` (or `--old-app-key=base64:...`).
2. `php artisan vulpload:import --dry-run`, then without `--dry-run`. It is idempotent, so run it again for a delta after freezing uploads in the old system.
3. Copy the old uploads directory into the uploads volume, then `php artisan upload:recalculate` and compare counts and sizes.
4. Route the domain hostnames to the `web` container (files, `/s/*`, `/api/upload*` all live on them), and redirect `/s/*` of the old site names to the same path on the domain.

## Development

```
composer install && pnpm install
cp .env.example .env && php artisan key:generate
php artisan migrate
pnpm dev            # or: pnpm build
php artisan serve
```

Checks: `php artisan test`, `pnpm lint`, `pnpm typecheck`, `pnpm test`, `composer docs:export` (then `git diff api.json` must be empty).
PHPUnit uses in-memory SQLite locally; CI runs it on PostgreSQL 16.

## License

MIT
