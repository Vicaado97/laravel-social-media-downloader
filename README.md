# Social Media Downloader API

Laravel 13 API for authorized image, video, GIF and mixed gallery downloads. Resolve a link, choose items, then download one file or an ordered ZIP. The server adds no branding. It can prefer a clean source, reject unconfirmed ones or use the source variant.

**Status** — This is a working backend for local or self-hosted use. It has six API operations and recognizes 26 source names. Availability varies by post, provider, location and permissions. See [verification results](#verification-results) before promising platform coverage. This repository does not deploy a public service.

[OpenAPI 3.1 specification](postman/specs/openapi.yaml) · [HTTP test client](examples/smoke.php) · [Platform rules](app/Media/Platforms.php) · [Environment settings](.env.example)

## Start locally

Install Git, PHP 8.3 or newer, Composer 2, FFmpeg with FFprobe and the PHP extensions for Laravel, cURL, fileinfo, PDO SQLite, mbstring, XML and ZIP. Use 64-bit PHP with process execution enabled. Docker Compose runs the optional [Cobalt v11 service](https://github.com/imputnet/cobalt/blob/main/docs/run-an-instance.md) for social links. The application, workers and storage run on the host. No frontend build is required.

Use PowerShell or a Linux terminal with access to the private repository.

```sh
git clone https://github.com/Vicaado97/social-media-downloader-api.git
cd social-media-downloader-api
composer setup
docker compose up -d cobalt
php artisan media:doctor
php artisan test
```

`composer setup` installs the locked dependencies, creates the local configuration and SQLite file if missing, generates an application key if needed, and migrates the database. The tests use an isolated in-memory database. If Docker is unavailable, set `COBALT_URL=` in `.env` and skip the Docker command. The direct file routes, registered originals and native sources can run independently. Wait for Cobalt to start before running the doctor.

Run each of these commands in a **separate terminal** in the project directory.

```sh
php artisan serve --host=127.0.0.1 --port=8000
```

```sh
php artisan queue:work --sleep=1 --tries=1 --timeout=240
```

```sh
php artisan schedule:work
```

### Verify a full download

The included test client submits a [public-domain JPEG](https://commons.wikimedia.org/wiki/File:Example.jpg), waits for the worker, checks the actual transfer and deletes the export. It prints the result without printing the token. Use a fourth terminal.

**PowerShell**

```powershell
$env:MEDIA_TOKEN = (php artisan media:token local-test).Trim()
php examples/smoke.php
php artisan media:token local-test --revoke
Remove-Item Env:MEDIA_TOKEN
```

**Linux or macOS**

```bash
export MEDIA_TOKEN="$(php artisan media:token local-test)"
php examples/smoke.php
php artisan media:token local-test --revoke
unset MEDIA_TOKEN
```

To check your own post before revoking the test token, run `php examples/smoke.php "YOUR_POST_URL" --authorized`. Add `--clean-only` to require confirmed clean media. Use `MEDIA_ORIGIN` to set another trusted API origin without the `/api/v1` suffix. The script deletes its test output. Your application should save the signed response directly to retain a copy.

## API flow

Use `Accept: application/json` and `Authorization: Bearer <token>` for the first five operations and `Content-Type: application/json` for POST bodies. Use a per-client token issued by `php artisan media:token CLIENT_NAME`. Reusing the same client name issues another token for that same identity. The revoke command invalidates all tokens for the named client. Never ship a shared server credential inside a mobile app or expose it to the browser.

| Operation | Expected result |
| --- | --- |
| GET `/api/v1/platforms` | Configured provider flags, potential media types and limits. Call the doctor for a connectivity check. |
| POST `/api/v1/resolve` | 201 with a resolution ID, platform, provider, expiry and one-based item positions. |
| POST `/api/v1/downloads` | 202 with a new job ID. A matching replay of an optional `Idempotency-Key` returns the existing job with 200. |
| GET `/api/v1/downloads/{id}` | Job state, processed and total items, error or signed file URL. Poll at the suggested `Retry-After` interval. |
| DELETE `/api/v1/downloads/{id}` | 204. Cancel pending work or remove an export and invalidate further file requests. |
| GET `/api/v1/downloads/{id}/file` | Pass the returned signed query exactly. No bearer token is needed. Anyone holding a valid URL can access the file until expiry or deletion. |

### 1. Resolve a post

Only confirm rights for media you own or are allowed to download. A public link alone is insufficient. Respect creator preferences, platform terms and access controls. The API cannot independently determine every platform's permission settings.

```json
{
  "url": "https://upload.wikimedia.org/wikipedia/commons/a/a9/Example.jpg",
  "rights_confirmed": true,
  "quality": "max",
  "watermark": "prefer_clean"
}
```

`quality` is a provider preference. Options are `max`, `2160`, `1440`, `1080`, `720`, `480` and `360`, all strings. The API does not upscale files. A direct URL can resolve before the worker has fetched and inspected the bytes.

### 2. Create a download

Substitute the **resolution** ID from the previous response. Omit `positions` to select every item. For multiple positions, the server sorts them in post order and defaults to ZIP. For one position the default is a single file.

```json
{
  "resolution_id": "0193b330-e78a-7542-995c-30caea716834",
  "positions": [1],
  "format": "file"
}
```

Use a fresh `Idempotency-Key` header for a new request. Reuse the same key and payload after a connection error. A different selection with the same active key returns 409.

### 3. Poll and save

Poll using the **download** ID from step 2. The job moves from `queued` to `processing` and then to `completed` or `failed`. An HTTP 200 on the polling endpoint may describe a failed job. Inspect `data.status` and `data.error`. On completion, join `data.file_url` to the API origin. The path already contains `/api/v1`. Poll again for a new signed URL while the export remains available.

## Media sources

| Route | Supported input shapes | Important conditions |
| --- | --- | --- |
| Cobalt | TikTok video and slideshow links, Instagram posts, Reels, mixed carousels and public Stories, Facebook video links and Reels | Private self-hosted service. Some public posts fail upstream. A cover-only Reel is rejected. |
| Cobalt | X/Twitter, Pinterest, Reddit, Bluesky, Snapchat, Vimeo, Dailymotion, Twitch clips, Tumblr, Streamable, Loom, Bilibili, VK, OK, RuTube and Newgrounds | Specific single post, video or clip paths. Provider capabilities vary. |
| Conditional Cobalt | YouTube and Shorts | Remote YouTube processing is off by default. Only enable it for authorized use. |
| Native | Public, non-sensitive `mastodon.social` statuses with approved attachment hosts | Other Mastodon instances are outside this allowlist. |
| Native | Facebook photo ID links | Needs Graph credentials for the authorized client. |
| Direct files | Reddit, Pinterest, X, Imgur, Tenor, Giphy, Wikimedia Commons and Flickr | Exact approved CDN hosts and media paths. A regular gallery webpage is distinct from a direct file. |
| Optional metered service | TikTok, Instagram and Facebook | Select per client and platform. No automatic switch or paid request on Cobalt failure. |

### Watermark behavior

- `prefer_clean` is the default. Prefer the client's verified original and otherwise select a documented clean source where available. Inspect each returned `watermark` field.
- `clean_only` requires evidence for every resolved item. The API returns `422 CLEAN_COPY_UNAVAILABLE` if the provider cannot confirm that an item is clean.
- `source` requests the ordinary provider variant and skips registered originals.

The API does not crop, blur or erase attribution. Cobalt output is labeled `unknown`. The [TikTok adapter](https://docs.scrapecreators.com/v2/tiktok/video/) understands an explicit clean download variant and the provider's watermark flag. A watermark status is evidence about a source variant. Logos already present in a creator's original may remain.

To link verified originals to a client, first create that client with the token command. Run the following with your own URLs and local filenames. Use the same post URL for registration and resolution. The server stores the files privately until removed.

```sh
php artisan media:original CLIENT_NAME "POST_URL" first.jpg second.mp4 --confirm-clean
php artisan media:original CLIENT_NAME "POST_URL" --remove
```

### Configure providers

- The provided Compose file binds Cobalt to loopback. Its advertised `API_URL` must match Laravel's `COBALT_URL` exactly apart from a trailing slash. Set `COBALT_API_KEY` only if required by your instance. Use the [upstream API contract](https://github.com/imputnet/cobalt/blob/main/docs/api.md) for deployment changes.
- Facebook photos use `FACEBOOK_GRAPH_CLIENT`, `FACEBOOK_GRAPH_TOKEN` and `FACEBOOK_GRAPH_VERSION`. Provide a current version in the form `vN.N` and authorize only the appropriate client. Consult [Meta's Photo reference](https://developers.facebook.com/docs/graph-api/reference/photo/).
- Optional [Scrape Creators](https://docs.scrapecreators.com/) requests require `SCRAPECREATORS_API_KEY`, `SCRAPECREATORS_CLIENT` and a comma-separated `SCRAPECREATORS_PLATFORMS` list such as `tiktok`. This sends selected links to an external provider and may consume paid credits. It takes precedence for those social links on that client. Leave all three empty to keep the integration off.
- After a configuration change, clear or rebuild the config cache and restart queue workers. Never commit `.env` or social credentials.

## Verification results

These results describe the development checks on 27–28 December 2026. Third-party results can change.

| Check | Observed result |
| --- | --- |
| Fresh setup | Laravel 13.49, PHP 8.4, SQLite migrations, database queue and real HTTP client |
| Automated suite | 47 tests, 240 assertions. Includes 30 URL matching cases and mocked provider responses. |
| Real file transfer | Wikimedia JPEG, 9,022 bytes, and WebM, 9,500,335 bytes |
| Real social gallery | Bluesky post through Cobalt 11.7.1, four WebP items in a checked ZIP |
| Facebook | A Reel and a watch link resolved as videos. No media transfer verified on these examples. |
| Instagram | A ten-item mixed carousel and an ordinary video resolved. One Reel provided only its cover and some posts did not resolve. |
| TikTok | Both live Cobalt examples were unavailable. Clean-variant selection was verified with fixtures. |
| Credential-based routes | Simulated responses only. No Graph or metered provider credentials used. |

## Operations

- Use `php artisan media:doctor`, `php artisan route:list --path=api`, `php artisan schedule:list`, `composer validate --strict` and `vendor/bin/pint --test` during setup.
- Keep a supervised queue worker running in production. With the supplied 240-second job timeout, keep queue retry visibility at 300 seconds or longer. Use one scheduler per deployment. A Linux cron example is below. Replace the directory and PHP executable with the installation paths.
- Limits default to 35 items and 256 MiB in aggregate. The API throttles each client to 20 resolutions, 10 new download requests and 120 browsing requests per minute. Files are served through a separate throttle. Resolutions last up to five minutes by default and can expire sooner. Completed exports last 30 minutes. Signed links last at most five minutes. `media:prune` runs every five minutes.
- Serve only `public/`. Use HTTPS and private shared storage for API and workers. Preserve `APP_KEY`, redact query strings from access logs, restrict outbound network access, monitor disk space, and keep the extraction service unreachable from the public internet. On shared hosting, confirm support for long-lived workers, FFprobe and a separate Cobalt service before deploying.

```cron
* * * * * cd /path/to/social-media-downloader-api && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

| Symptom | Next check |
| --- | --- |
| Job remains queued | Start the queue worker and confirm both processes use the same database and queue. |
| Resolution expired | Resolve again and start the job promptly. |
| Provider unavailable | Run the doctor. Check the service address, credentials, source availability and provider health. |
| Video unavailable | A cover image alone cannot satisfy a Reel request. Use an authorized original when available. |
| Signed URL fails | Poll the job for a fresh URL, keep the entire query intact and check server time. |
| Invalid media | The worker rejected a corrupt, unsupported or mismatched file. Confirm FFprobe can run. |

## Design references

[YTSave](https://app.ytsave.to/en4/), [SaveTT](https://savett.cc/en1/download-tiktok-slide) and [FastDL](https://fastdl.app/faq) informed the user flow. [gallery-dl](https://github.com/mikf/gallery-dl), [yt-dlp](https://github.com/yt-dlp/yt-dlp) and [MeTube](https://github.com/alexta69/metube) informed gallery, format and queue design. [Cobalt](https://github.com/imputnet/cobalt) is the optional service used by this implementation and carries its own license. Laravel's notice is in [LARAVEL-LICENSE.md](LARAVEL-LICENSE.md).
