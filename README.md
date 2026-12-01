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
| `POST` | `/api/upload` | `upload_key` (root key) + `file`, optional `domain` (secondary domain) |
| `POST` | `/api/upload/{key}` | `file`; the key is the account's root key or a folder's key (the file lands in that folder) |
| `DELETE` | `/api/upload/{deleteKey}` | The `delete_url` from the upload response; no other auth |

Throttled to 400 requests/minute. These paths and the file URLs (`https://i.<domain>/{name}.{ext}`, `.jpg`, `p.png`) are stable.

## Domain topology

| Host | Serves |
|---|---|
| the `APP_URL` host | sign-in, dashboard, account and passkeys, **and** everything below |
| `PRIMARY_DOMAIN` (defaults to the `APP_URL` host) | `/s/*` share pages, `/api/upload*` |
| `SECONDARY_DOMAIN` (optional) | `/s/*` share pages, `/api/upload*` (folders can be switched to it) |
| `i.<PRIMARY_DOMAIN>`, `i.<SECONDARY_DOMAIN>` | the uploaded files, static, straight from the uploads volume (`docker/nginx.conf`) |

Sign-in is offered on the `APP_URL` host only. On the public domains (a separate primary domain, the secondary
domain and the `i.*` hosts) everything except share links, the upload API, `/health` and the files answers 404.
Only these hosts are accepted in the `Host` header. Route all of them to the `web` container; wildcard certificates
for `i.*` are the usual way.

## Configuration

| Variable | Default | |
|---|---|---|
| `APP_URL`, `APP_KEY` | | Public URL and encryption key. **Do not lose the key**: share tokens and 2FA secrets are encrypted with it. Its host is the only one that offers sign-in, and passkeys are bound to it |
| `PRIMARY_DOMAIN` | `APP_URL` host | public domain for share links and files, e.g. `example.com` |
| `SECONDARY_DOMAIN` | | optional second domain |
| `SESSION_DOMAIN` | `null` | set to the primary domain to share the session with subdomains |
| `IMAGE_SCHEME` | `https` | scheme of the `i.*` URLs |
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
No worker or scheduler is needed.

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

1. Configure the source: `IMPORT_DB_HOST`, `IMPORT_DB_PORT`, `IMPORT_DB_DATABASE`, `IMPORT_DB_USERNAME`, `IMPORT_DB_PASSWORD`, and `IMPORT_OLD_APP_KEY` (or `--old-app-key=base64:...`).
2. `php artisan vulpload:import --dry-run`, then without `--dry-run`. It is idempotent, so run it again for a delta after freezing uploads in the old system.
3. Copy the old uploads directory into the uploads volume, then `php artisan upload:recalculate` and compare counts and sizes.
4. Switch ingress for `i.*`, `/s/*` and `/api/upload*` on both domains.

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
