# Share Gallery Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show the photos and videos in an Erugo share as a full-width thumbnail gallery on the download page. Videos play inline, files can be selected to download only those, and browsing never counts as a download.

**Architecture:** A new `GenerateSharePreviews` job runs on its own `previews` queue after `CreateShareZip`. It makes a 600px WebP thumb for every image/video and a ≤1080p H.264 MP4 for every video, then deletes the loose originals. That deletion moves out of `CreateShareZip`. Signed, non-counting routes serve the thumbs and videos (with Range support). A new `POST download/selected` streams a zip of the chosen files and counts once. A new `shareGallery.vue` replaces the file list in `downloader.vue` when the share payload says `has_gallery`.

**Tech Stack:** Laravel 12 / PHP 8.4, ffmpeg + ffprobe, Imagick via `ThumbnailService`, `maennchen/zipstream-php` (new), Vue 3 `<script setup>`, SCSS with theme CSS variables, PHPUnit (sqlite in-memory).

**Spec:** `docs/superpowers/specs/2026-12-05-share-gallery-design.md`

## Global Constraints

- Branch `feature/share-gallery` in `/mnt/user/appdata/ascent-share-src`. Commit after every task. Commits end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.
- **Running tests:** the host has no ffmpeg, imagick or pdo_sqlite, so every PHP test runs in the dev image:
  - build once: `docker build -t erugo-dev/app docker/dev`
  - run: `docker run --rm --entrypoint sh -v "$PWD":/var/www/html -v ascent-vendor:/var/www/html/vendor -w /var/www/html erugo-dev/app -c "composer install -q && php artisan test --filter <Name>"`
  - Below, this is written as `TEST <Name>`.
- Tiles are **images** (`image/jpeg, image/png, image/gif, image/webp, image/avif, image/heic, image/heif`, DNG and PSD by `ThumbnailService` type/extension lists) and **videos** (`video/mp4, video/webm, video/quicktime`, or extensions `mp4, m4v, mov, webm`). Everything else, including PDF, audio and EPUB, goes under "Other files".
- Thumb: `ThumbnailService` size `medium` (600px), WebP, at `storage/app/shares/thumbs/{share id}/{file id}_medium.webp` (from `thumbCacheFilename($id,'medium')`).
- Video preview: `storage/app/shares/previews/{share id}/{file id}.mp4`. ffmpeg flags: `-c:v libx264 -profile:v high -preset veryfast -crf 23 -vf "scale='min(1920,iw)':'min(1080,ih)':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2" -c:a aac -b:a 128k -movflags +faststart`.
- Browsing (thumb/video routes) **never** calls `createDownloadRecord()`. `download/selected` calls it **exactly once per request**.
- Signed preview URLs come from `URL::temporarySignedRoute` and expire after **12 hours**. They are only emitted in `formatSharePublic`, which runs only after the password check.
- Frontend uses only existing theme CSS variables (`--panel-*`, `--primary-button-*`, `--panel-border-radius`, `--button-border-radius`). All new strings go through `$t()` with keys added to `resources/js/i18n/en.json`. Other locales fall back to English.
- Keep changes to existing upstream files small: new logic goes in new files (`SharePreviewService`, `GenerateSharePreviews`, `ShareGalleryController`, `shareGallery.vue`, `_gallery.scss`).

## Review Focus

1. **A video that ffmpeg can't decode or that has no audio track** (stills-only MOV, a corrupt file): that file's status becomes `failed`, the rest of the share still gets previews, and the originals are still deleted. *(Task 2 test `test_one_bad_file_does_not_stop_the_rest`. Task 1 test `test_video_without_audio_still_transcodes`.)*
2. **File names with spaces, `#`, `%`, unicode or nested folders** in `download/selected` and in the zip entry paths: the right file is found and keeps its folder path in the zip. *(Task 5 test `test_selected_zip_keeps_paths_with_odd_names`.)*
3. **Someone POSTs file ids from another share, or an empty list**, to `download/selected`: 422, nothing is counted. *(Task 5 tests.)*
4. **A signed URL used after the share expired, was deleted, or hit its limit:** 410/404, even though the signature is still valid. *(Task 4 test `test_signed_url_stops_working_when_share_expires`.)*
5. **A share whose files are added while its preview job is queued:** the originals are never deleted while the zip is missing. Previews end up made for every image/video. *(Task 3 test `test_previews_job_skips_delete_when_zip_missing`.)*

---

### Task 1: Preview storage + `SharePreviewService`

**Files:**
- Create: `database/migrations/2026_12_06_000000_add_preview_columns_to_files.php`
- Modify: `app/Models/File.php` (fillable + casts)
- Create: `app/Services/SharePreviewService.php`
- Test: `tests/Feature/SharePreviewServiceTest.php`

**Interfaces:**
- Produces:
  - columns `files.preview_status` (string, default `'none'`, values `none|pending|ready|failed`) and `files.duration_seconds` (nullable float)
  - `SharePreviewService::kindFor(File $file): ?string`, which returns `'image'|'video'|null`
  - `SharePreviewService::thumbPath(Share $share, File $file): string`
  - `SharePreviewService::videoPath(Share $share, File $file): string`
  - `SharePreviewService::generate(Share $share, File $file, string $sourcePath): bool`, which writes the thumb (and the MP4 + `duration_seconds` for video), sets `preview_status` to `ready`/`failed`, saves, and returns success
  - `SharePreviewService::deleteFor(Share $share, File $file): void`
  - `SharePreviewService::copyAll(Share $from, Share $to, array $fileIdMap): void` (old id → new id)
  - `SharePreviewService::deleteAllFor(Share $share): void`

- [ ] **Step 1: Build the dev image** (`docker build -t erugo-dev/app docker/dev`) and confirm `TEST PasswordShareAccessTest` passes before any change.
- [ ] **Step 2: Write failing tests** in `SharePreviewServiceTest`:
  - `test_kind_for_classifies_files`: `photo.jpg`/`image/jpeg` → `image`. `IMG.HEIC`/`application/octet-stream` → `image`. `clip.MOV`/`video/quicktime` → `video`. `doc.pdf` → `null`. `song.mp3` → `null`.
  - `test_generates_image_thumb`: a 1600×900 JPEG made with GD. After `generate()` it returns true, the thumb exists, its `getimagesize` width is 600, and `preview_status === 'ready'`.
  - `test_generates_video_preview_and_duration`: a 3s 2560×1440 test clip with audio, made with `ffmpeg -f lavfi -i testsrc=size=2560x1440:rate=25 -f lavfi -i sine -t 3`. Checks: the MP4 exists, ffprobe height is 1080, `duration_seconds` is between 2.9 and 3.1, and the thumb exists.
  - `test_video_without_audio_still_transcodes`: a `testsrc` clip with no audio. Returns true, the MP4 exists.
  - `test_bad_video_marks_failed`: 1 KB of random bytes named `x.mp4`. `generate()` returns false, `preview_status === 'failed'`, and no MP4 is left behind.
  - `test_copy_and_delete_all`: after `copyAll`, the files exist under the new share id. After `deleteAllFor`, both `thumbs/{id}` and `previews/{id}` are gone.
- [ ] **Step 3: Run** `TEST SharePreviewServiceTest`. Expected: FAIL (class not found).
- [ ] **Step 4: Implement.** Write the migration, update the model (`'duration_seconds' => 'float'`), and write the service. Thumbs go through `ThumbnailService::generateThumbnailFromPath($src, $dest, $type, $name, 600)`. Run ffmpeg/ffprobe with `Symfony\Component\Process\Process` (array args, timeout `null`). Write the MP4 to `{dest}.part` and rename on success. ffprobe duration: `-v error -show_entries format=duration -of csv=p=0`.
- [ ] **Step 5: Run** `TEST SharePreviewServiceTest`. Expected: PASS.
- [ ] **Step 6: Commit** `feat(gallery): preview storage and generation service`

### Task 2: `GenerateSharePreviews` job on its own queue

**Files:**
- Create: `app/Jobs/GenerateSharePreviews.php`
- Modify: `app/Jobs/CreateShareZip.php` (replace `removeSourceFolder` + its call with a dispatch. Make `removeSourceFolder` `public static`-callable or move it to the job.)
- Modify: `config/queue.php`: add connection `'previews' => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE','jobs'), 'queue' => 'previews', 'retry_after' => 86400, 'after_commit' => false]`
- Modify: `docker/alpine/supervisord.conf` and the dev image's supervisord config, if it has one: add `[program:eurgo-previews-worker]` with `command=php /var/www/html/artisan queue:work previews --queue=previews --sleep=3 --tries=1 --timeout=0 --max-time=3600`, `numprocs=1` and the other keys copied from `eurgo-queue-worker`
- Test: `tests/Feature/GenerateSharePreviewsTest.php`

**Interfaces:**
- Consumes: `SharePreviewService` (Task 1).
- Produces: `GenerateSharePreviews::dispatchFor(Share $share): void`, which sets every image/video file without `ready` to `pending` and dispatches onto connection `previews`, queue `previews`. Job properties: `$timeout = 0`, `$tries = 1`. Cache lock name `"share-previews:{share id}"` (used by Task 3).

**Job behaviour:** take the lock with a 24h TTL. If it's held, `release(60)`. For each file with `pending` status, find its source in the loose folder (`storage/app/shares/{share->path}/{full_path}/{name}`, using `PathGuard` as `CreateShareZip` does) and call `generate`. A file whose source is missing becomes `failed`. Afterwards, if `file_count > 1` **and** `{path}.zip` exists **and** `share->status === 'ready'`, delete the loose folder and dispatch `RecalculatePhysicalStorage`. Otherwise leave it. Single-file shares never delete. If the job fails for good (`failed()` method), mark remaining `pending` files as `failed` and apply the same guarded delete.

- [ ] **Step 1: Write failing tests:**
  - `test_create_share_zip_dispatches_previews_and_keeps_folder`: `Queue::fake()`, a 2-file share. After `CreateShareZip` runs: the zip exists, the loose folder **still exists**, `GenerateSharePreviews` was pushed on queue `previews`, and both image files are `pending`.
  - `test_job_makes_previews_then_removes_folder`: run the job inline (`(new GenerateSharePreviews($share))->handle(app(SharePreviewService::class))`). Thumbs exist, statuses are `ready`, and the folder is gone.
  - `test_one_bad_file_does_not_stop_the_rest`: one good JPEG plus one corrupt `.mp4`. Statuses come out `ready` and `failed`, and the folder is removed.
  - `test_single_file_share_keeps_its_file`: a single JPEG. Status `ready`, the file is still on disk.
  - `test_pdf_only_share_dispatches_nothing`: a 2-PDF share. No job is pushed, and the folder is removed by `CreateShareZip`'s old path. (Keep the direct delete when there is nothing to preview.)
- [ ] **Step 2: Run** `TEST GenerateSharePreviewsTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the job, the `CreateShareZip` change, the queue connection and the supervisord program.
- [ ] **Step 4: Run** `TEST GenerateSharePreviewsTest`, then the full suite `TEST ""`. Expected: all pass (existing `AddFilesEndToEndTest` included).
- [ ] **Step 5: Commit** `feat(gallery): generate previews on a dedicated queue before removing originals`

### Task 3: Keep previews right when shares change

**Files:**
- Modify: `app/Http/Controllers/UploadsController.php`: `addFilesToShare` (wrap the restore → re-zip section in `Cache::lock("share-previews:{id}")->block(30)`) and `replaceShareFile` (after the swap, `deleteFor` the old file and `GenerateSharePreviews::dispatchFor`)
- Modify: `app/Jobs/CreateShareZip.php`: it already calls `dispatchFor`, which re-marks **every** image/video not `ready`, so old shares get backfilled when files are added
- Modify: `app/Http/Controllers/SharesController.php` `cloneShare`: after cloning rows, call `SharePreviewService::copyAll($share, $clone, $idMap)` and copy `preview_status`/`duration_seconds` onto the cloned rows
- Modify: `app/Models/Share.php` `cleanFiles()`: call `SharePreviewService::deleteAllFor($this)` next to the existing thumbs cleanup (replacing it)
- Test: `tests/Feature/SharePreviewLifecycleTest.php`

**Interfaces:**
- Consumes: Task 1 service methods, Task 2 `dispatchFor` and lock name.

- [ ] **Step 1: Write failing tests:**
  - `test_previews_job_skips_delete_when_zip_missing`: delete the zip after dispatch, then run the job. The folder still exists.
  - `test_adding_files_previews_old_and_new_files`: an old share whose files are `none` gets one JPEG added. After the jobs run, **all** of its images are `ready`.
  - `test_replacing_single_file_swaps_preview`: the old thumb is gone and the new file is `ready`.
  - `test_clone_copies_previews`: the clone's thumb paths exist and the statuses match.
  - `test_clean_files_removes_previews`: after `cleanFiles()`, `thumbs/{id}` and `previews/{id}` are gone.
- [ ] **Step 2: Run** `TEST SharePreviewLifecycleTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the four hooks.
- [ ] **Step 4: Run** `TEST SharePreviewLifecycleTest` plus `TEST AddFilesEndToEndTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(gallery): keep previews in step with add, replace, clone and delete`

### Task 4: Signed gallery routes + share payload

**Files:**
- Create: `app/Http/Controllers/ShareGalleryController.php`
- Modify: `routes/api.php`, next to the public share download routes:
  - `GET /shares/{share}/gallery/{file}/thumb` → `thumb`, name `shares.gallery.thumb`
  - `GET /shares/{share}/gallery/{file}/video` → `video`, name `shares.gallery.video`
  - both with `->middleware('signed')`
- Modify: `app/Http/Controllers/SharesController.php`: in `formatSharePublic`, add `preview` to each file and `has_gallery` to the share
- Test: `tests/Feature/ShareGalleryRoutesTest.php`

**Interfaces:**
- Consumes: `SharePreviewService::kindFor/thumbPath/videoPath`.
- Produces: per-file payload key `preview`: either `null` (not an image/video) or `{ kind: 'image'|'video', status, thumb_url: ?string, video_url: ?string, duration_seconds: ?float }`. The URLs are set only when `status === 'ready'`. `video_url` is set only for video. Share key `has_gallery: bool` is true if any image/video file has status ≠ `none`. The frontend (Task 6) reads exactly these keys.

**Route checks, in order:** share by `long_id`, 404 if missing or `isGone()`. File belongs to the share and `preview_status === 'ready'`, else 404. `isPastExpiry()` → 410. Limit reached → 410. `checkShareAccess()` false → 403. Then return `ThumbnailService::fileResponseWithCaching($path,'image/webp')` for thumbs, or `response()->file($path, ['Content-Type'=>'video/mp4','Accept-Ranges'=>'bytes'])` (`BinaryFileResponse`, which handles Range) for video. Extract `checkShareAccess` into a trait or make it public on `SharesController` rather than duplicating it.

- [ ] **Step 1: Write failing tests:**
  - `test_payload_has_gallery_and_signed_urls`: a ready JPEG + a ready MP4 + a PDF. `has_gallery` is true. The JPEG has a `thumb_url` containing `signature=` and `expires=`, and a `null` `video_url`. The MP4 has both URLs. The PDF's `preview` is `null`.
  - `test_old_share_has_no_gallery`: all files `none` → `has_gallery` is false.
  - `test_locked_share_payload_has_no_urls`: a password share loaded without a password → the response contains no `gallery/` string.
  - `test_thumb_does_not_count_download`: GET `thumb_url` returns 200 `image/webp`, and `download_count` stays 0. No `Download` rows.
  - `test_video_supports_range`: GET `video_url` with `Range: bytes=0-99` returns 206 with `Content-Length: 100`.
  - `test_unsigned_or_tampered_url_rejected`: the URL without `signature`, and with a changed file id, both return 403.
  - `test_signed_url_stops_working_when_share_expires`: set `expires_at` to the past → 410. Set the limit reached → 410. Soft-delete the share → 404.
- [ ] **Step 2: Run** `TEST ShareGalleryRoutesTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the controller, routes and payload (`URL::temporarySignedRoute('shares.gallery.thumb', now()->addHours(12), ['share'=>$share->long_id,'file'=>$file->id])`).
- [ ] **Step 4: Run** `TEST ShareGalleryRoutesTest` and `TEST PasswordShareAccessTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(gallery): signed non-counting thumb and video routes`

### Task 5: Download selected files

**Files:**
- Modify: `composer.json` / `composer.lock`: `composer require maennchen/zipstream-php:^3` (run inside the dev container)
- Modify: `routes/api.php`: `Route::post('/shares/{share}/download/selected', [SharesController::class, 'downloadSelected'])->name('shares.downloadSelected')->middleware('throttle:share-download')`
- Modify: `app/Http/Controllers/SharesController.php`: add `downloadSelected(Request $request, string $shareId)`
- Test: `tests/Feature/DownloadSelectedTest.php`

**Interfaces:**
- Produces: `POST /api/shares/{longId}/download/selected`, a form-encoded body with `files[]=<id>` (1..n) and optionally `password`. With one id it responds exactly as `downloadFile` would for that file's path (reuse it by calling `downloadFile($shareId, $path)`). With several, it streams `application/zip` named `{share name sanitized}-selection.zip`, with entries at `{full_path}/{display_name}`, stored uncompressed (`CompressionMethod::STORE`). Each source is read from the share zip with `ZipArchive::getStream`, or from disk for single-file shares.

**Checks:** the same password, expiry, limit and access checks as `downloadFile`, in the same order and with the same responses. `files` must be a non-empty array of integers that all belong to this share, else 422 before anything is counted. Call `createDownloadRecord()` once before streaming. If it returns null → 410.

- [ ] **Step 1: Write failing tests:**
  - `test_two_files_stream_as_zip_and_count_once`: response 200 `application/zip`. Opening the body (saved to a temp file) with ZipArchive gives exactly those 2 entries with the right bytes. `download_count === 1`.
  - `test_one_file_downloads_directly`: the `Content-Disposition` contains the file's name, and the count is 1.
  - `test_selected_zip_keeps_paths_with_odd_names`: files `Day 1/café #2 100%.jpg` and `Day 2/a b.mov` → entries keep those exact paths.
  - `test_foreign_or_empty_ids_rejected`: an id from another share → 422. `files=[]` → 422. In both cases `download_count === 0`.
  - `test_password_and_limit_enforced`: a password share with no or a wrong password → 401. Limit reached → 410.
- [ ] **Step 2: Run** `TEST DownloadSelectedTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `downloadSelected`.
- [ ] **Step 4: Run** `TEST DownloadSelectedTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(gallery): download selected files as one counted download`

### Task 6: Gallery UI on the download page

**Files:**
- Create: `resources/js/components/shareGallery.vue`
- Create: `resources/js/styles/_gallery.scss` (imported where `_downloader.scss` is)
- Modify: `resources/js/components/downloader.vue`: when `share.has_gallery`, render `<share-gallery>` instead of `.share-name` / `.stats` / file list / download buttons, and add the class `download-panel-content--gallery` to the root so the panel widens to `min(1400px, 95vw)`. Keep the locked, expired, limit and not-found branches unchanged. Poll `getShare` every 15s while any file preview is `pending`.
- Modify: `resources/js/i18n/en.json`: add keys `gallery.other_files` "Other files", `gallery.selected` "{n} selected", `gallery.select_all` "Select all", `gallery.clear` "Clear", `gallery.download_selected` "Download {n} selected", `gallery.download_all` "Download all", `gallery.preparing` "Preparing preview…"

**Interfaces:**
- Consumes: the Task 4 payload keys, and the Task 5 endpoint via a hidden form POST (same pattern as `downloadPasswordProtectedFiles`, one `<input name="files[]">` per id, plus `password` when the share is protected).
- Props: `share` (object), `shareCode` (string), `password` (string). Emits `download-all` (`downloader.vue` runs its existing handler).

**UI** (the mockup is `.superpowers/brainstorm/*/content/gallery-erugo-style.html` in the scratch clone; the spec's section 3 is the source of truth):
- **Header bar:** `--primary-button-background-color` background, share name on the left, a button on the right. The button reads **Download all** or **Download {n} selected**. While n > 0, a "{n} selected · Select all · Clear" line shows.
- **Stat chips and banners:** the existing chips (size, count, expiry) and processing/failed banners, then the sender's message.
- **Grid:** `grid-template-columns: repeat(auto-fill, minmax(160px, 1fr))`, gap 6px, square tiles, `object-fit: cover`, `loading="lazy"`, a 1.04 scale on hover. Grouped under small headings per top-level folder only when there are 2 or more top-level folders.
- **Video tile:** a ▶ badge in the middle and the duration as `m:ss` in the bottom right. Clicking the tile body swaps in `<video :src="video_url" controls playsinline autoplay>` with `object-fit: contain` on a dark background. Only one video plays at a time: keep a `playingId` ref.
- **Selection:** a round check top-left on every tile and every "Other files" row. It shows on hover, and always when `(hover: none)` matches or when n > 0. Clicking a photo tile body toggles it only when n > 0. Selected tiles get a 3px outline in `--primary-button-background-color`.
- **Tile status:** `pending` shows a neutral tile with a spinner (`Loader2` from lucide, as `downloader.vue` uses). `failed` shows a neutral tile with a file icon and the name.
- **Mobile:** below 600px the header stacks and the grid min is 110px.

- [ ] **Step 1: Implement** the component, styles, the `downloader.vue` switch and the i18n keys.
- [ ] **Step 2: Run** `npm ci && npm run build` and `node tests/frontend/static-checks.mjs` on the host. Expected: the build succeeds and the checks report no FAIL.
- [ ] **Step 3: Manual check in the dev stack** (`docker compose up -d`, then upload a share with 3 JPEGs, 1 MOV and 1 PDF), in a browser on the LAN:
  - the gallery appears, with tiles showing "Preparing" and then the thumbs
  - the MOV plays in its tile, and starting it again from another tile stops the first
  - select 2 tiles and download them: you get a zip of 2 files, and `download_count` goes up by 1
  - reload the page and play the video: `download_count` doesn't change
  - a password share shows nothing until it's unlocked, then shows the gallery
  - a share with only PDFs looks exactly like it does today
  - resize the window to phone width
  - switch the Erugo theme: the gallery colours follow it
- [ ] **Step 4: Commit** `feat(gallery): full-width gallery with inline video and selection`

### Task 7: Ship as an image

**Files:**
- Create: `.github/workflows/ascent-image.yml`: on push to `main`, build `docker/alpine/Dockerfile` and push `ghcr.io/hazz210/ascent-share:latest` and `:sha` using `GITHUB_TOKEN` (`packages: write`)

- [ ] **Step 1:** Write the workflow (copy the build steps from the upstream release workflow if one exists in `.github/workflows`, retargeted).
- [ ] **Step 2:** Locally run `docker build -f docker/alpine/Dockerfile -t ascent-share:test .`. Expected: success. Then `docker run --rm ascent-share:test supervisorctl -c /etc/supervisord.conf avail` (or grep the copied config) lists `eurgo-previews-worker`.
- [ ] **Step 3: Commit** `ci: build Ascent Share image`
- [ ] **Step 4: Stop.** Switching the live `Erugo` container on VAULT to the new image is a separate step, done only with Harry's go-ahead, after a backup of `/mnt/user/appdata/erugo`.
