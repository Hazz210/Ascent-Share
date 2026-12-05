<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksShareAccess;
use App\Models\File;
use App\Models\Share;
use App\Services\SharePreviewService;
use App\Services\ThumbnailService;
use Illuminate\Support\Facades\URL;

/**
 * Serves the gallery's thumbs and videos on the public share page. The URLs
 * are signed and only handed out with the share's details (so after any
 * password check). Viewing them never counts as a download.
 */
class ShareGalleryController extends Controller
{
  use ChecksShareAccess;

  private const URL_LIFETIME_HOURS = 12;
  private const MAX_CACHE_SECONDS = 3600;

  /**
   * The 'preview' entry for a file in the public share payload: null when the
   * file gets no gallery tile.
   */
  public static function previewPayload(Share $share, File $file): ?array
  {
    $kind = app(SharePreviewService::class)->kindFor($file);
    if ($kind === null) {
      return null;
    }

    $ready = $file->preview_status === 'ready';
    $params = ['share' => $share->long_id, 'file' => $file->id];

    return [
      'kind' => $kind,
      'status' => $file->preview_status,
      'thumb_url' => $ready ? self::signedUrl('shares.gallery.thumb', $params) : null,
      'video_url' => $ready && $kind === SharePreviewService::KIND_VIDEO ? self::signedUrl('shares.gallery.video', $params) : null,
      'duration_seconds' => $file->duration_seconds,
    ];
  }

  public function thumb(SharePreviewService $previews, $shareId, $fileId)
  {
    return $this->serve($previews, $shareId, $fileId, function (Share $share, File $file) use ($previews) {
      $path = $previews->thumbPath($share, $file);
      return is_file($path) ? app(ThumbnailService::class)->fileResponseWithCaching($path, 'image/webp') : null;
    });
  }

  public function video(SharePreviewService $previews, $shareId, $fileId)
  {
    return $this->serve($previews, $shareId, $fileId, function (Share $share, File $file) use ($previews) {
      $path = $previews->videoPath($share, $file);
      if ($previews->kindFor($file) !== SharePreviewService::KIND_VIDEO || !is_file($path)) {
        return null;
      }
      return response()->file($path, ['Content-Type' => 'video/mp4', 'Accept-Ranges' => 'bytes']);
    });
  }

  private static function signedUrl(string $route, array $params): string
  {
    return URL::temporarySignedRoute($route, self::urlExpiry(), $params, absolute: false);
  }

  /**
   * The next hour boundary plus the URL lifetime, so every visit within the
   * same hour gets the same URLs and the browser can reuse its cached thumbs
   * and videos. The URLs therefore last between 12 and 13 hours.
   */
  public static function urlExpiry(): \Illuminate\Support\Carbon
  {
    return now()->startOfHour()->addHour()->addHours(self::URL_LIFETIME_HOURS);
  }

  /**
   * Run the same share checks as a download, minus the password (the signed
   * URL is only given out once that has passed) and minus counting it.
   */
  private function serve(SharePreviewService $previews, $shareId, $fileId, callable $respond)
  {
    $share = Share::where('long_id', $shareId)->first();
    if (!$share || $share->isGone()) {
      return response()->json(['error' => 'Share not found'], 404);
    }

    $file = $share->files()->whereKey($fileId)->first();
    if (!$file || $file->preview_status !== 'ready' || $previews->kindFor($file) === null) {
      return response()->json(['error' => 'File not found'], 404);
    }

    if ($share->isPastExpiry()) {
      return response()->json(['error' => 'Share expired'], 410);
    }

    if ($share->download_limit != null && $share->download_count >= $share->download_limit) {
      return response()->json(['error' => 'Download limit reached'], 410);
    }

    if (!$this->checkShareAccess($share)) {
      return response()->json(['error' => 'Access denied'], 403);
    }

    $response = $respond($share, $file);
    if (!$response) {
      return response()->json(['error' => 'File not found'], 404);
    }

    // Private and no longer than the signed URL lives (capped at an hour), so
    // shared caches never keep it and revoking access takes effect quickly.
    $maxAge = max(0, min((int) request()->query('expires') - now()->getTimestamp(), self::MAX_CACHE_SECONDS));
    $response->headers->set('Cache-Control', 'private, max-age=' . $maxAge);

    return $response;
  }
}
