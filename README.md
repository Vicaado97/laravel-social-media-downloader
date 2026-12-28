# Droply · Laravel Social Media Downloader

Laravel 13 website, API, Telegram bot and monitoring dashboard for authorized image, video, GIF and mixed gallery downloads. Resolve a link, choose items, then save individual files or an ordered ZIP. The server adds no branding. It can prefer a clean source, reject unconfirmed ones or use the source variant.

**Self-hosted downloads** — Instagram and TikTok profiles run in Laravel with no scraping service, API key or paid credits. Your server contacts the social networks and their file hosts directly. The included Docker Compose configuration can run Cobalt locally for additional sources. Telegram needs its own bot token only if you enable the bot.

**Status** — This self-hosted application has nine versioned API operations and recognizes 26 source names. Availability varies by post, provider, location and permissions. See [verification results](#verification-results) before promising platform coverage. This repository does not deploy a public service.

[Web downloader](#web-downloader) · [Profile downloads](#profile-downloads) · [Admin dashboard](#admin-dashboard) · [Telegram bot](#telegram-bot) · [OpenAPI 3.1 specification](postman/specs/openapi.yaml) · [HTTP test client](examples/smoke.php) · [Platform rules](app/Media/Platforms.php) · [Environment settings](.env.example)

## Start locally

Install Git, PHP 8.3 or newer, Composer 2, FFmpeg with FFprobe and the PHP extensions for Laravel, cURL, DOM, fileinfo, PDO SQLite, mbstring, XML and ZIP. Use 64-bit PHP with process execution enabled. Docker Compose runs the optional [Cobalt v11 service](https://github.com/imputnet/cobalt/blob/main/docs/run-an-instance.md) for social links. The application, workers and storage run on the host. No frontend build is required.

Use PowerShell or a Linux terminal.

```sh
git clone https://github.com/Vicaado97/laravel-social-media-downloader.git
cd laravel-social-media-downloader
composer setup
docker compose up -d cobalt
php artisan media:doctor
php artisan test
```

`composer setup` installs the locked dependencies, creates the local configuration and SQLite file if missing, generates an application key if needed, and migrates the database. The tests use an isolated in-memory database. If Docker is unavailable, set `COBALT_URL=` in `.env` and skip the Docker command. Profile downloads, full Instagram and TikTok post URLs, direct files, registered originals and native sources can run independently. Wait for Cobalt to start before running the doctor.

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

## Web downloader

Open [the home page](http://127.0.0.1:8000/) once the server and worker are running. Choose **Try example** to load a public-domain photo. Select **Download**, check the selection and save the resulting file. A signed link can be refreshed in the result dialog while its export exists.

The website uses Blade, local Poppins fonts, SVG icons and plain JavaScript. It needs no npm build or client-side API key. It uses separate session-scoped clients under `/web` and Laravel CSRF protection. The token and signed URL operations are available under `/api/v1`. API clients, web sessions and Telegram chats have separate job ownership. An API client’s private originals are never shared with anonymous visitors.

**Best quality** keeps the best file supplied by the provider. Web, API and Telegram users can choose a cap of 2160p, 1440p, 1080p, 720p, 480p or 360p. Larger videos are resized with FFmpeg to MP4 using H.264 and AAC when audio is present. The limit applies to the shorter side, including portrait videos. Smaller files stay at source resolution. Photo dimensions are preserved. These are quality ceilings, not a list of verified source renditions. Source byte limits still apply before conversion. Install FFmpeg with the `libx264` encoder and set `MEDIA_FFMPEG` and `MEDIA_FFPROBE` if the executables are outside the worker's PATH.

### Previews, background jobs and resume

- Choose **Preview** beside a photo or video for a private JPEG thumbnail. The server uses an available cover or reads up to 16 MiB of source media, then caches the thumbnail for up to three minutes. An unavailable preview leaves the download option available.
- On an enabled Instagram or TikTok profile, select **Choose specific posts** to review public posts, toggle groups and download selected items from the current page. The full export option scans all available pages up to the configured limits. The social network may withhold older posts.
- Use **Downloads** to return to recent jobs from the same session. A queue worker keeps preparing files after the dialog closes. The page can show a completion alert while open, including when the tab is in the background and browser notifications are enabled. Closing the tab stops browser notifications.
- The current file shows transfer rate after a measurable interval. Remaining time appears when the server knows the size. The worker retries interrupted or transient media transfers up to twice within its time budget. An expired source requires a fresh lookup.
- **Save with pause & resume** uses 4 MiB ranges, validates each response and renews a private link when needed. Pause takes effect between blocks. Keep the tab open while paused. Supported browsers write to a file on disk. Without a file picker the in-page control is available for files up to 64 MiB. The standard download button remains available and the HTTP endpoint supports byte ranges for native clients.

### Upgrade an existing checkout

Back up the database. Keep the existing application key. Change `SESSION_DRIVER=array` to `SESSION_DRIVER=file` in the existing `.env` on a single host, or use shared Redis sessions for multiple hosts. Ensure that the web process can write to `storage/framework/sessions`. The existing setup command does not overwrite an old environment file.

```sh
git pull --ff-only origin main
composer install
php artisan config:clear
php artisan migrate
php artisan queue:restart
php artisan media:doctor
php artisan test
```

Start the server, worker and scheduler as shown above. Run production workers under a process supervisor. A frontend and a busy queue must share the same database, cache, key and private storage. Use HTTPS, `APP_DEBUG=false` and secure cookies in production.

### Choose a delivery format

A single item downloads directly. For a gallery, select one or more items. With multiple items, choose **Individual files** for a separate button per item or **ZIP archive** to save the selection together. Profiles offer the same choice after you select the media type. The website starts with individual files selected. A refresh button renews expired links while the job is still available.

The website shows elapsed time while checking a link, waiting for a worker and preparing files. For multiple items, the percentage tracks files prepared once the total is known. A moving bar covers discovery, individual transfers and ZIP finalization. Browser download controls report the final transfer to your device. Reduced-motion preferences disable the decorative animations.

For an existing installation, apply the new database migration and restart long-running workers when deploying this version.

```sh
php artisan migrate --force
php artisan queue:restart
```

## Admin dashboard

Create the first administrator with a hidden password prompt. Replace the example address with your own.

```sh
php artisan admin:create admin@example.com
```

Open [the dashboard](http://127.0.0.1:8000/admin). There is no public registration, default password or shared administrator API token. To replace a password and invalidate old operator sessions, use `php artisan admin:create admin@example.com --reset`. Operator access expires after eight hours or earlier if the session expires.

- The dashboard refreshes every five seconds while visible. Filter by web, API or Telegram, then choose today, seven days or 30 days. The chart uses UTC. The status filter affects the latest 40 matching events.
- A request is a download job or a failed provider resolution after recognizing a supported URL. Invalid inputs, duplicate jobs and successful lookups without a download are excluded. Completion means the file was prepared. Telegram upload and fallback link outcomes are reported separately.
- Health shows the Cobalt connectivity check, queue depth, worker heartbeat, recent cleanup run, bot configuration, storage access and free space. A busy worker may miss a heartbeat. A recent cleanup run can be manual. Telegram configuration alone does not prove delivery.
- Monitoring retains operational metadata for 30 days. The activity table excludes source URLs, file contents, private links, chat IDs and user names. Scheduled pruning also removes unused anonymous identities. Delivery through Telegram creates a separate copy in that chat.

### System controls

Open **Admin → System controls** at `/admin/system` with an operator account.

- Review current storage, worker reservations, outbound allowance, disk space, up to 50 recent active or failed jobs, and the most frequent issues. The 24-hour completion rate uses completed and failed requests. A platform with no observations is shown separately. Provider reachability can change between requests.
- Retry a failed preparation up to three times while the job and resolution are valid. Permissions are checked again. An unsuccessful resolution has no job to retry. A manual cleanup runs the same retention rules as `media:prune`, including expired files, orphaned folders and aged monitoring records.
- Pause a platform across channels, or enable maintenance with a public notice. Existing private links retain their expiry. Per-chat and Telegram-wide restrictions still apply.
- Set job size and item limits within the server ceilings. File retention is 1–1,440 minutes. The storage budget covers completed exports and active reservations. Leave headroom for temporary files, ZIP assembly, thumbnails, registered originals and the database.
- Storage and daily outbound limits default to unlimited. Outbound accounting charges authorized file and range response lengths, JPEG previews and attempted Telegram payloads. An interrupted connection or failed upload can still consume quota. Network billing may differ. The daily limit resets at midnight UTC.
- Update the display name, logo, accent, search title, description and indexing preference. Uploaded logos are public. Use a PNG, JPEG or WebP up to 256 KiB and 1,500 pixels per side.

## Telegram bot

On a deployed site, sign in and go to **Admin → Telegram → Bot settings**. Paste the token from [BotFather](https://t.me/BotFather) and click **Connect bot**. Droply checks the bot identity, detects the username, creates the webhook secret and registers the callback. Use **Test connection** to check the configuration. These checks do not send a chat message.

- The web server needs a public HTTPS `APP_URL` and a working queue. Serve `/api/telegram/webhook` with its `X-Telegram-Bot-Api-Secret-Token` header intact. Use a shared persistent cache and the same application key across processes. Never include bot credentials in an issue, URL, log or Git commit.
- **Bot settings** supports pause, resume, test, webhook repair, same-bot token replacement, disconnect, custom welcome text, new-user approval, daily limits, upload size and optional fallback links. Connection details are encrypted in the database using `APP_KEY`. Existing environment credentials still work until an admin connection takes over. Disconnecting never reactivates old environment credentials. Droply refuses to replace an unrelated webhook.
- **Platforms** switches affect Telegram only. Disable any source or toggle them all. Allowing a source does not configure a missing provider. Existing website and API behavior stays independent.
- **Users** lists people who message the connected bot privately after this upgrade. Search by name, username or exact Telegram ID. Approve, block, unblock or choose **Manage** to change personal limits and source restrictions. Turning off a platform for everyone takes priority. A blank individual limit inherits the default, while 0 means unlimited. Each confirmation counts once, including failed provider lookups. Limits reset at midnight UTC.
- Settings are read on each request and queue job. Access is checked again on confirmation, preparation, delivery and signed-link redemption. Already delivered chat files cannot be recalled. An in-flight transfer may already be underway. Pausing or blocking prevents further access while the restriction remains in effect.
- The directory stores Telegram profiles, encrypted chat IDs, counters, timestamps and restrictions to enforce access. It does not retrieve earlier chat history. These records persist until removed from the database. The separate admin change log is pruned after 90 days. Restrict dashboard access to trusted operators and redact search parameters from server logs.

To test, send `/start` privately, then send an authorized HTTPS post link. Confirm the platform and choose a video quality. Single posts with one item arrive directly. Choose **Preview first** to request a thumbnail before selecting quality. For galleries or profiles, choose **Individual files**, **ZIP archive** or **Telegram album**. Albums group 2–10 compatible photos and MP4s within the configured size budget. Telegram can compress media. Choose individual documents to preserve files. Incompatible files, single items and rejected groups use document delivery. Each individual file arrives as a separate document. The gallery lookup uses one request, even when you choose several files. The hosted upload cap is 50,000,000 bytes, configurable downward. When enabled, oversized exports or failed uploads can receive a private five-minute link. Document uploads and temporary links both count as deliveries.

The bot edits a progress message while preparing and delivering jobs. Use **Cancel download** or `/cancel` to stop active work. Use `/history` for the current chat’s recent jobs. Removing a job revokes private links. Files that already reached the chat remain there.

For upgrades, drain previously queued Telegram jobs before switching code. Apply migrations, clear stale configuration and restart workers once. Later settings changes require no restart. Environment-only deployments may still set `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET` (32–256 letters, digits, hyphens or underscores) and `TELEGRAM_UPLOAD_BYTES`. CLI tools include `php artisan telegram:check`, `php artisan telegram:webhook` and `php artisan telegram:webhook --remove`. Use the admin disconnect action for a managed bot.

Official references include [webhook registration](https://core.telegram.org/bots/api#setwebhook), [callback acknowledgements](https://core.telegram.org/bots/api#answercallbackquery) and [file uploads](https://core.telegram.org/bots/api#senddocument).

## Profile downloads

Paste an Instagram profile URL such as `https://www.instagram.com/example/` or a TikTok profile URL such as `https://www.tiktok.com/@example`. Confirm permission and choose **Photos**, **Videos** or **All media**. Choose individual files or ZIP archives, then select **Prepare download**. The website shows progress and the files available so far. Each batch contains up to 15 files. In Telegram, the bot checks the user's access and the platform switch before processing a request. Each confirmed profile counts as one request toward that user's daily limit.

1. In **Admin → Profiles**, enable Website, Authenticated API or Telegram and click **Save settings**. The channels start off. A website switch enables requests from public visitors.
2. Set **Pages per profile** (default 5, maximum 100) and **Pages per day** (default 10 across channels, resets at midnight UTC). These protect your server's storage and processing capacity. One page can require several requests to the social network. Each attempted page counts even if the network declines it.
3. Keep the queue worker and scheduler running. Download parts promptly. Each file and its temporary link expire independently. The scan itself expires after 30 minutes.

Laravel reads Instagram's public profile preview and requests older posts when available. Instagram frequently shares only recent posts. TikTok's public profile supplies an identifier for the post listing. The worker follows each next page, stops on repeated cursors and removes duplicate post IDs. No additional Python tools or Cobalt process are required for profile links.

Use only public posts you own or have permission to save. Private content, restricted downloads and unavailable videos are skipped. A single expired image does not discard other files in the same batch. Partial results include the available files or archives and show which limits or failures affected the export. Even a completed scan only covers the media the network made available.

To start a scan with the API, send a JSON body to `POST /api/v1/profiles`. Use `photos`, `videos` or `both`. Use `format: "files"` for individual downloads or `format: "zip"` for archives. Omitting `format` preserves ZIP delivery for API clients. Optional `quality` and `watermark` follow the single-post settings.

```json
{
  "url": "https://www.instagram.com/example/",
  "selection": "both",
  "format": "files",
  "rights_confirmed": true
}
```

Poll `GET /api/v1/profiles/{id}` with the same token. With individual delivery, read `data.parts[].files[].file_url`. ZIP archives use `data.parts[].file_url`. A result can be `processing`, `completed`, `partial` or `failed`. While `scanning` is true, more parts can appear. Each part reports `processed` and `total` item counts. Check `note`, `skipped_posts`, `skipped_files` and the part errors. Use `DELETE /api/v1/profiles/{id}` to stop further pages and remove the export. Page attempts already made still count toward the daily limit.

## Verify a full download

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

Use `Accept: application/json` and `Authorization: Bearer <token>` for every operation except the signed file route and `Content-Type: application/json` for POST bodies. Use a per-client token issued by `php artisan media:token CLIENT_NAME`. Reusing the same client name issues another token for that same identity. The revoke command invalidates all tokens for the named client. Never ship a shared server credential inside a mobile app or expose it to the browser.

| Operation | Expected result |
| --- | --- |
| GET `/api/v1/platforms` | Configured provider flags, potential media types and limits. Call the doctor for a connectivity check. |
| GET `/api/v1/history` | Up to 40 unexpired downloads and profile exports for this client. |
| GET `/api/v1/previews/{id}/{position}` | Private JPEG preview for a resolution and one-based item position. |
| POST `/api/v1/profiles/browse` | Use `url`, `rights_confirmed`, `selection` and optional `watermark`. Repeat with the same fields and the returned `next` token for more. Submit the page’s resolution ID and selected positions to the download endpoint. |
| POST `/api/v1/downloads/{id}/retry` | Requeue a failed job if its source is still valid, up to three times. |
| POST `/api/v1/resolve` | 201 with a resolution ID, platform, provider, expiry and one-based item positions. |
| POST `/api/v1/downloads` | 202 with a new job ID. A matching replay of an optional `Idempotency-Key` returns the existing job with 200. |
| GET `/api/v1/downloads/{id}` | Job state, processed and total items, error or signed file URLs. Poll at the suggested `Retry-After` interval. |
| DELETE `/api/v1/downloads/{id}` | 204. Cancel pending work or remove an export and invalidate further file requests. |
| POST `/api/v1/profiles` | 202 with a scan ID for an authorized Instagram or TikTok profile. |
| GET `/api/v1/profiles/{id}` | Progress and per-file links or numbered ZIP parts. |
| DELETE `/api/v1/profiles/{id}` | 204. Cancel scanning and remove the parts. |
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

Substitute the **resolution** ID from the previous response. Omit `positions` to select every item. For multiple positions, the server sorts them in post order and defaults to ZIP. For one position the default is a single file. Set `"format": "files"` for separate links in `data.files[]`. Each entry includes `position`, `filename`, `bytes` and `file_url`. The job-level `file_url` and `filename` are null in this mode.

```json
{
  "resolution_id": "0193b330-e78a-7542-995c-30caea716834",
  "positions": [1],
  "format": "file"
}
```

Use a fresh `Idempotency-Key` header for a new request. Reuse the same key and payload after a connection error. A different selection with the same active key returns 409.

The optional `quality` field on `POST /downloads` enforces a local video size cap. Use the same string choices as in step 1. The default is `max`. During a transfer, `data.transfer` may contain the current position, received and total bytes, bytes per second and estimated seconds remaining. Profile parts expose the same fields.

### 3. Poll and save

Poll using the **download** ID from step 2. The job moves from `queued` to `processing` and then to `completed` or `failed`. An HTTP 200 on the polling endpoint may describe a failed job. Inspect `data.status` and `data.error`. On completion, join `data.file_url` or each `data.files[].file_url` to the API origin. The path already contains `/api/v1`. Poll again for a new signed URL while the export remains available.

## Media sources

| Route | Supported input shapes | Important conditions |
| --- | --- | --- |
| Cobalt | TikTok video and slideshow links, Instagram posts, Reels, mixed carousels and public Stories, Facebook video links and Reels | Private self-hosted service. Some public posts fail upstream. A cover-only Reel is rejected. |
| Cobalt | X/Twitter, Pinterest, Reddit, Bluesky, Snapchat, Vimeo, Dailymotion, Twitch clips, Tumblr, Streamable, Loom, Bilibili, VK, OK, RuTube and Newgrounds | Specific single post, video or clip paths. Provider capabilities vary. |
| Conditional Cobalt | YouTube and Shorts | Remote YouTube processing is off by default. Only enable it for authorized use. |
| Native | Public, non-sensitive `mastodon.social` statuses with approved attachment hosts | Other Mastodon instances are outside this allowlist. |
| Native | Full Instagram and TikTok post URLs and public profiles | Reads the public pages on your server, including embedded media, slideshows and carousels. A post may be missing or restricted. |
| Native fallback | Reddit public image posts, galleries and silent clips, Snapchat Spotlight, OK.ru, Bilibili, VK and Newgrounds | Requires matching public post data and supported media hosts. Bilibili requires download permission and an eligible single stream. A page may be restricted, removed or lack an accessible file. |
| Native | Facebook photo ID links | The public page must identify the requested photo and link to a Facebook media host. |
| Direct files | Reddit, Pinterest, X, Imgur, Tenor, Giphy, Wikimedia Commons and Flickr | Exact approved CDN hosts and media paths. A regular gallery webpage is distinct from a direct file. |

### Watermark behavior

- `prefer_clean` is the default. Prefer the client's verified original and otherwise select a documented clean source where available. Inspect each returned `watermark` field.
- `clean_only` requires evidence for every resolved item. The API returns `422 CLEAN_COPY_UNAVAILABLE` if the provider cannot confirm that an item is clean.
- `source` requests the ordinary provider variant and skips registered originals.

The app preserves existing attribution. The local Cobalt service labels its output `unknown`. Native TikTok and Instagram processing requires explicit source metadata to label a file `clean` or `present`. Otherwise it uses `unknown`. Strict mode may return no files, particularly on Instagram. Registered originals apply to single posts.

To link verified originals to a client, first create that client with the token command. Run the following with your own URLs and local filenames. Use the same post URL for registration and resolution. The server stores the files privately until removed.

```sh
php artisan media:original CLIENT_NAME "POST_URL" first.jpg second.mp4 --confirm-clean
php artisan media:original CLIENT_NAME "POST_URL" --remove
```

### Self-hosted processing

- The included Cobalt container listens on loopback. Use `COBALT_URL=http://127.0.0.1:9000` and match its advertised `API_URL`. The application accepts only loopback, localhost or the Docker service name `cobalt`. Leave `COBALT_URL=` empty to disable the container. Hosted downloader endpoints are rejected.
- When local Cobalt is configured, supported single-post links use that instance. For a full Instagram or TikTok URL, Laravel can read the public post directly if the local service is unavailable. Profile scanning always runs in PHP. No browser cookies or social-account passwords are required.
- On upgrade, retire any old downloader credentials in your deployment. The current code ignores the old provider configuration and any encrypted key left in the legacy settings table. Existing channel switches and limits are preserved. Clear cached configuration and restart queue workers so they load the new code.
- The optional Telegram bot communicates with Telegram's own servers. HTTPS, a bot token and a running queue are still required for delivery.

## Verification results

These results describe the development checks on 27–28 December 2026. Third-party results can change.

| Check | Observed result |
| --- | --- |
| Fresh setup | Laravel 13.49, PHP 8.4, SQLite migrations, database queue and real HTTP client |
| Automated suite | 106 tests, 1,056 assertions. Includes 30 URL matching cases, session isolation, account controls, quality conversion and mocked provider responses. |
| Real file transfer | Wikimedia JPEG, 9,022 bytes, and WebM, 9,500,335 bytes |
| Real social gallery | Bluesky post through Cobalt 11.7.1, four WebP items in a checked ZIP |
| Web browser | Chromium desktop and mobile layouts. Saved a real JPEG, selected only images 2 and 4 from a live Bluesky gallery and verified both ZIP entries, then downloaded a 640 × 360 MP4 using the 360p control. |
| Dashboard | Signed in with a temporary test account, checked the live charts and services, changed filters and confirmed logout blocked further access. |
| Transfer recovery | Chromium resumed a 9 MiB test file after a simulated interruption and expired signed URL. Verified every byte and the recorded range usage. |
| Operations | Tested desktop and mobile system settings, maintenance, health reporting, cleanup, retry rules, admin access and storage limits. |
| Additional live checks | Downloaded an image from an X post and direct images from Reddit and Pinterest. Reddit post requests were denied. Facebook photo and Snapchat samples were unavailable. VK and Newgrounds declined requests. Bilibili and OK.ru returned video sources, with no file transfer verified. |
| Telegram | Simulated Bot API responses with real Laravel queue, thumbnail, progress edits, cancellation, history, album, document and ZIP requests, signed links and replay protection. No live bot credentials or registered public webhook were used. |
| Facebook | A Reel and a watch link resolved as videos. No media transfer verified on these examples. |
| Instagram | The native reader resolved a standalone image. A live public profile shared six recent posts. Three photos passed ZIP verification, two video links resolved and one video was restricted. Instagram did not expose older posts. |
| TikTok | The native reader listed 78 distinct posts across six pages on the tested profile. A single video and a four-image post resolved. Two pages of photos produced ZIPs of 11 and 5 images. |
| Individual downloads | In Chromium, downloaded photos 2 and 4 from a live TikTok gallery, all four items in a ZIP, and four separate WebP files from Bluesky. One-page profile tests verified both formats with 3 Instagram photos and 11 TikTok photos. |
| Profile exports | Verified three real ZIPs via the HTTP API, database worker and signed links with local Cobalt disabled. Used silent video fixtures for conversion and mixed-gallery tests. Checked channel settings, picker and ZIP transfer in desktop and mobile Chromium. |

## Operations

- Use `php artisan media:doctor`, `php artisan route:list --path=api`, `php artisan schedule:list`, `composer validate --strict` and `vendor/bin/pint --test` during setup.
- Keep a supervised queue worker running in production. With the supplied 240-second job timeout, keep queue retry visibility at 300 seconds or longer. Use one scheduler per deployment. A Linux cron example is below. Replace the directory and PHP executable with the installation paths.
- Limits default to 35 items and 256 MiB in aggregate. The API throttles each client to 20 resolutions, 10 new download requests and 120 browsing requests per minute. Files are served through a separate throttle. Resolutions last up to five minutes by default and can expire sooner. Completed exports last 30 minutes. Signed links last at most five minutes. `media:prune` runs every five minutes.
- Serve only `public/`. Use HTTPS and private shared storage for API and workers. Preserve `APP_KEY`, redact query strings from access logs, restrict outbound network access, monitor disk space, and keep the extraction service unreachable from the public internet. On shared hosting, confirm support for long-lived workers, FFprobe and a separate Cobalt service before deploying.

```cron
* * * * * cd /path/to/laravel-social-media-downloader && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

| Symptom | Next check |
| --- | --- |
| Job remains queued | Start the queue worker and confirm both processes use the same database and queue. |
| Resolution expired | Resolve again and start the job promptly. |
| Provider unavailable | Run the doctor. Check the local container, network connectivity and public access to the post. |
| Video unavailable | A cover image alone cannot satisfy a Reel request. Use an authorized original when available. |
| Signed URL fails | Poll the job for a fresh URL, keep the entire query intact and check server time. |
| Invalid media | The worker rejected a corrupt, unsupported or mismatched file. Confirm FFprobe can run. |

## Design references

[YTSave](https://app.ytsave.to/en4/), [SaveTT](https://savett.cc/en1/download-tiktok-slide) and [FastDL](https://fastdl.app/faq) informed the user flow. [gallery-dl](https://github.com/mikf/gallery-dl), [yt-dlp](https://github.com/yt-dlp/yt-dlp) and [MeTube](https://github.com/alexta69/metube) informed gallery, format and queue design. [Cobalt](https://github.com/imputnet/cobalt) is the optional service used by this implementation and carries its own license. Laravel's notice is in [LARAVEL-LICENSE.md](LARAVEL-LICENSE.md). Poppins, Lucide and Simple Icons notices are in [NOTICES.txt](public/assets/NOTICES.txt).
