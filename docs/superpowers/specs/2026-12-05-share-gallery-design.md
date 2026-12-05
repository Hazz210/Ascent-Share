# Share gallery: design

Date: 2026-12-05
Repo: Hazz210/Ascent-Share (fork of ErugoOSS/erugo)

## Intent and why

Ascent Productions delivers photo and video shoots to clients through Erugo share links.
Right now a client who opens the link sees only a folder-style file list and a "Download"
button. Harry wants clients to **see what they're getting** first: every photo and video
shown as a thumbnail in a full-width gallery, with videos playable right in their tile.
The files themselves still come through the existing "Download all".

## Goals

- When a share contains photos or videos, the download page opens as a full-width
  thumbnail gallery of all of them.
- Video thumbnails show a ▶ badge and the duration. Clicking one plays that video
  **inside its tile** (a browser-friendly 1080p copy, not the original).
- Any other files (PDFs, text and so on) are listed under the gallery as "Other files".
- Clients can **select** any photos, videos and other files and download just those.
  One file downloads as itself, and several download as one zip. **Download all** still
  works as it does now.
- Browsing the gallery and playing videos **does not** count as a download: it doesn't
  increment `download_count`, doesn't use up `download_limit`, and doesn't send the
  "your share was downloaded" email.
- It looks like the rest of Erugo: the same frosted panel over the background image,
  the theme's primary colour for the header bar, the Outfit font, theme CSS variables
  throughout, and 10px corners. Ascent branding comes from the Erugo theme, not
  hard-coded colours.

## Non-goals

- **No full-screen viewer or lightbox.** Clicking a photo thumbnail does nothing.
- No previews for RAW camera formats beyond what `ThumbnailService` already supports
  (it does support DNG and PSD).
- No gallery for shares created before this ships, since their originals have already
  been deleted (see "Existing shares").
- No changes to the uploader, the admin UI or the mobile app API.

## Anti-goals (a failure even if it works)

- A client who just browses the gallery uses up the download limit, or triggers the
  "downloaded" email.
- The page looks bolted on: new colours, fonts or chrome that don't follow the theme.
- Clients wait on a spinner because previews are made on demand when the link is first
  opened.
- Password-protected shares leak thumbnails or videos to anyone without the password.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (picked)** | Make previews in the background when the share is processed, before the original files are deleted | Quick, smooth gallery. Pro camera MOVs (ProRes/HEVC) still play. About 5–10% extra disk. The cost is extra processing time on VAULT. |
| B | Keep the originals next to the zip and serve them directly | Simplest, but doubles disk use. Clients load full-size files, and many MOVs won't play in Chrome. |
| C | Make previews on demand from the zip the first time the gallery is opened | Nothing extra up front, but the first client waits, possibly for minutes on video. |

Harry picked **A**. For layout he picked the **full-width gallery page** (option C of
the layout mockups), styled like Erugo and kept minimal. He then cut the viewer and
asked for videos to play inline in their tiles.

## How it fits the current code

- `app/Jobs/CreateShareZip.php`: after upload, zips the share folder and then
  **deletes the loose originals** (`removeSourceFolder`). Single-file shares aren't
  zipped, and the file stays on disk. Previews must therefore be made from the loose
  files before they are deleted.
- `app/Services/ThumbnailService.php`: already makes WebP thumbnails at small (200),
  medium (600) and large (1200) px from a path, for images, HEIC, DNG, PSD, video
  (an ffmpeg frame), PDF and so on. `ffmpeg` is already in the Docker image
  (`docker/alpine/Dockerfile`).
- The share thumbnail cache already exists at `storage/app/shares/thumbs/{share id}/`,
  used by the mobile app's `AppSharesController@fileThumbnail`. `Share::cleanFiles()`
  (around `app/Models/Share.php:303`) already deletes that folder when a share is
  removed.
- `SharesController@downloadFile` and `@download` both call `createDownloadRecord()`,
  which increments the count and sends the email. That's why the gallery needs its own
  routes.
- `resources/js/components/downloader.vue` renders the download panel. Styles are in
  `resources/js/styles/_downloader.scss` and the theme variables are in
  `resources/js/style.scss`.
- Queue worker (`docker/alpine/supervisord.conf`):
  `queue:work --tries=3 --max-time=3600`, with Laravel's default 60s job timeout.

## Design

### 1. Generating previews (backend)

- New job **`GenerateSharePreviews(Share $share)`**. `CreateShareZip` dispatches it
  after the zip is written, **instead of** deleting the loose originals itself. The
  preview job deletes them once it's done (or once it has failed for good), so disk use
  still ends at one copy plus previews.
- The share is marked `ready` as soon as the zip exists, exactly as now, so
  **Download all works straight away**. Previews fill in behind it.
- **Which files become tiles (builder-check call):** only images (JPEG, PNG, GIF, WebP,
  AVIF, HEIC/HEIF, DNG, PSD) and videos. PDFs, audio and EPUB are **not** tiles. They go
  under "Other files" even though `ThumbnailService` could thumbnail them.
- For each image/video file:
  - **Thumbnail:** `medium` (600px) WebP at
    `storage/app/shares/thumbs/{share id}/{file id}_medium.webp`, via the existing
    `thumbCacheFilename()`.
  - **Video** (`THUMB_VIDEO_TYPES`, plus `.mov`, `.mp4`, `.m4v`, `.webm` by extension):
    also a preview MP4 at `storage/app/shares/previews/{share id}/{file id}.mp4`: H.264
    High, AAC, scaled to fit within 1920×1080 (never upscaled), `-preset veryfast`,
    `-crf 23`, `-movflags +faststart`. Also record the duration, from ffprobe.
- Record per-file preview state so the frontend knows what's ready. Proposed: a
  `preview_status` (`none|pending|ready|failed`) column and a `duration_seconds` column
  on `files`, via a migration.
- **Own queue and worker (builder-check call):** the job goes on a dedicated `previews`
  queue, served by a second supervisord program (`queue:work --queue=previews
  --timeout=0 --tries=1`, numprocs=1), with `retry_after` raised for it. That way, a
  long transcode never holds up `CreateShareZip`, emails or cleanup for other shares.
  The job has a long timeout (`public $timeout = 0`) and `tries = 1`. It must work through files one at a time so a single bad file can't
  fail the whole share: a file that fails gets `failed`, and the job carries on.
- Single-file shares: same job, run against the file that stays on disk, and it
  doesn't delete anything.
- **Changes to a share while previews are pending (builder-check call):** the preview
  job takes a per-share cache lock (`Cache::lock("share-previews:{id}")`), and so do
  `addFilesToShare` and clone. Before deleting the loose folder, the job checks that the
  share's zip still exists and that the share isn't mid-rebuild. If either check fails,
  it leaves the folder for the next `CreateShareZip`/preview run to clean up.
- **Adding files to an existing share** (which unpacks the zip and re-zips): the re-run
  previews **every image/video file without a ready preview**, not only the new files.
  As a side effect, a pre-existing share gets a gallery the first time files are added
  to it.
- **Replacing the file of a single-file share** (`replaceShareFile`): delete the old
  file's thumb/preview and dispatch the preview job for the new file. **Cloning a share**: copy (or hard-link) the
  `thumbs/{id}` and `previews/{id}` folders to the clone's id.
- **Deleting a share**: also remove `storage/app/shares/previews/{share id}/`, next to
  the existing thumbs cleanup.

### 2. Serving previews (backend)

- New public routes, without the download throttle and without `createDownloadRecord()`:
  - `GET /api/shares/{longId}/gallery/{fileId}/thumb`, which returns the WebP, cacheable
  - `GET /api/shares/{longId}/gallery/{fileId}/video`, which returns the MP4 with
    **HTTP Range support** so seeking works. Use `BinaryFileResponse` (Symfony handles
    Range).
- Access checks are the same as for downloads: share exists and isn't gone, not past
  expiry, `checkShareAccess()` passes, and **download limit not reached** (the gallery
  goes away along with everything else when the limit is hit). None of them increment
  the count.
- **Passwords:** `<img>` and `<video>` tags can't send a password. So the share payload
  that `getShare` returns (only after the password check passes, as now) includes a
  **signed, expiring URL** for each previewable file, made with
  `URL::temporarySignedRoute` and valid for about 12h. The routes require a valid
  signature. Shares without a password use the same signed URLs, so there's only one
  code path.
- The share payload gains, per file: `preview: { status, thumb_url, video_url,
  duration_seconds, kind: 'image'|'video' }`, plus a share-level `has_gallery` boolean. It is true only when at least
  one image/video file has a `preview_status` other than `none`, so shares from before
  this ships look exactly as they do now.

- **Download selected (new):** `POST /api/shares/{longId}/download/selected` with
  `{ files: [fileId, ...], password? }`. It has the same checks as `downloadFile`
  (password, expiry, limit, access, `throttle:share-download`), and calls
  `createDownloadRecord()` **once per request**, so one selected download counts as one
  download, like Download all. For a single file it behaves exactly like `downloadFile`.
  For several files, it streams a zip built from the share's zip entries (or from the
  loose file for single-file shares), stored uncompressed (photos and video don't
  compress), keeping each file's folder path. Preferred: stream it with
  `maennchen/zipstream-php` so a large selection starts downloading at once, with no
  temp file. Fallback: build a temp zip and `deleteFileAfterSend`, the way
  `LivesharesController@downloadFiles` does. The frontend submits it as a hidden form
  POST (same pattern as the existing password-protected download) so the browser handles
  the file.

### 3. Download page (frontend)

- `downloader.vue`: when `has_gallery` is true, render a new **`shareGallery.vue`** in
  place of the file list. Otherwise the page stays exactly as it is now.
- Layout (see mockup `gallery-erugo-style.html`): the existing frosted panel stretches
  wide (roughly `min(1400px, 95vw)`) and becomes:
  - a header bar in the theme's primary colour, with the share name on the left and
    **Download all** on the right (same handler as now, including the
    password-protected form)
  - the existing stat chips (size, file count, expiry) and the processing/failed
    banners, unchanged
  - the sender's message, if there is one (as now)
  - the thumbnail grid: `repeat(auto-fill, minmax(160px, 1fr))` with square tiles,
    `object-fit: cover`, a light hover zoom and lazy-loaded images
    (`loading="lazy"`)
  - **"Other files"**: a list of the non-previewable files with their sizes, styled
    like the existing file rows, each with a select check
- **Video tiles:** a ▶ badge in the middle and the duration in the bottom right.
  Clicking swaps the tile to a `<video controls playsinline>` (with `object-fit:
  contain` on a dark tile background) that starts playing. Only one video plays at a
  time, so starting another pauses the first.
- **Selecting:** each tile (and each "Other files" row) has a round check in its
  top-left corner. It appears on hover, and is always visible on touch devices and once
  anything is selected. Clicking the check toggles selection. Once at least one item is
  selected, clicking anywhere on a **photo** tile also toggles it. Video tiles still play
  on a body click, so their check is the only way to select them. Selected tiles get a
  theme-coloured outline. While anything is selected, the header shows
  "**{n} selected** · Select all · Clear" and the header button changes from **Download
  all** to **Download {n} selected**. "Other files" rows are no longer individually
  clickable to download. Selecting is how you get a single file.
- **Tiles that aren't ready yet** (`pending`): a neutral tile with a small spinner.
  `failed` / `none`: a neutral tile with a file-type icon and the file name. The
  gallery polls the share again every 15s while any tile is pending.
- Folders: the grid is **flat, in the share's file order**. If the share has more than
  one top-level folder, each folder gets a small heading above its own section of the
  grid.
- Mobile: the same grid flows to 2–3 columns, and the header stacks.
- All colours, radii and fonts come from existing theme CSS variables. Any new strings
  go through `$t()` with keys added to the i18n files.

## Existing shares

Shares created before this ships have no loose originals. They get no gallery
(`has_gallery` stays false) and look exactly as they do now. A backfill command that
extracts from the zip could be added later, but it is out of scope.

## Constraints

- PHP/Laravel backend and Vue 3 `<script setup>` frontend, as now. Ship as a Docker
  image built from the fork (separate deployment task).
- VAULT is 8 CPUs / 32 GB and shared with Frigate and Plex. Video transcodes run one at
  a time on the single existing queue worker.
- Keep the diff contained (new job, new controller methods/routes, new component, small
  hooks into existing files) so upstream Erugo updates still merge cleanly.

## Left to the builder

- Exact migration shape for preview state, if a better place than `files` turns up.
- ffmpeg flags beyond those given, as long as output is H.264/AAC MP4 with faststart and
  at most 1080p.
- Test coverage: feature tests that download-selected counts exactly once and rejects
  file ids from other shares, that the gallery routes don't increment `download_count`,
  reject bad signatures, respect expiry/limit/password, and serve Range requests. Plus a
  job test that originals are removed only after previews are done.
