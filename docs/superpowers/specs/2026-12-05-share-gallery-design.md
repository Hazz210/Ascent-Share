# Share page gallery: design

Status: draft, awaiting the owner's approval. Do not write product code until approved.
After approval, write an implementation plan before coding.

## Intent
Recipients of a share should see its photos and videos displayed nicely, not just a file list.

## Goals
- Photo and video grid on the public share page.
- Click to view large, with previous and next.
- Existing download buttons keep working.

## Not in this version
Favourites, comments, approvals, editing.

## Must not happen
- Viewing a preview counts as a download, uses up a download limit or sends a download email.
- Previews bypass password, expiry, deletion, download-limit or private-share checks.
- Changes to the live container before the owner agrees and a backup exists.

## Approaches
1. Fork and add a gallery to the share page. **Chosen.** One system; upstream updates must be merged.
2. Same, then offer it upstream. Less upkeep if accepted; acceptance not certain.
3. Separate gallery tool. No fork to maintain; second system and likely double uploads.

## How it works today (read from the code)
- `app/Services/ThumbnailService.php`: images, video and more; sizes small 200, medium 600, large 1200 px.
- `Api/App/AppSharesController::fileThumbnail`: login-only. Caches the small size in
  `storage/app/shares/thumbs/{shareId}/`, extracting from the zip for multi-file shares.
- `app/Models/Share.php` removes that cache folder on cleanup.
- Public page: `resources/js/components/downloader.vue`; routes in `routes/api.php`;
  `SharesController::read` and `downloadFile` (the latter records a download).

## Proposed design
- New public preview route (medium for grid, large for viewer) with the same access checks as
  `downloadFile`, but no download record. Its own rate limit, sized for a grid of many files.
- Generate on first view and cache. Reuse the existing generation and extraction code
  by sharing it, not copying it.
- Grid loads lazily. Files with no preview show an icon and download button.
- Video: play formats the browser supports; otherwise still image plus download.
  Seeking needs range requests, so multi-file videos need an unpacked, cached copy that is
  removed with the share.

## Open points for the plan
- How the browser sends the share password for image and video requests without putting it in a URL.
- Disk limit for cached video copies; large camera originals may be too big to play.
- Confirm the cache is cleared when a file in a share is replaced.
- Check the version running live and whether upgrading changes the database.

## Testing and rollout
Add feature tests for access checks and for previews not counting as downloads.
Run in a separate test container with its own data. Back up, then ask before updating live.
