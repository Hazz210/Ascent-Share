<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Makes the gallery previews for a share's photos and videos: a medium WebP
 * thumb for every tile, plus a browser-friendly H.264 MP4 for videos.
 *
 * Thumbs live in the share's existing thumb cache folder
 * (storage/app/shares/thumbs/{share id}) and videos in
 * storage/app/shares/previews/{share id}.
 */
class SharePreviewService
{
    public const KIND_IMAGE = 'image';
    public const KIND_VIDEO = 'video';

    public const VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'webm'];

    private const THUMB_SIZE = 'medium';

    private ThumbnailService $thumbnails;

    public function __construct(?ThumbnailService $thumbnails = null)
    {
        $this->thumbnails = $thumbnails ?? new ThumbnailService();
    }

    /**
     * 'image' or 'video' for files that get a gallery tile, null otherwise.
     */
    public function kindFor(File $file): ?string
    {
        $type = $file->type;
        $ext = strtolower(pathinfo((string) $file->name, PATHINFO_EXTENSION));

        if (in_array($type, ThumbnailService::THUMB_VIDEO_TYPES, true) || in_array($ext, self::VIDEO_EXTENSIONS, true)) {
            return self::KIND_VIDEO;
        }

        if (
            in_array($type, ThumbnailService::THUMB_IMAGE_TYPES, true)
            || $this->thumbnails->isHeicFile($type, $file->name)
            || $this->thumbnails->isDngFile($type, $file->name)
            || $this->thumbnails->isPsdFile($type, $file->name)
        ) {
            return self::KIND_IMAGE;
        }

        return null;
    }

    public function thumbPath(Share $share, File $file): string
    {
        return $this->thumbDir($share) . '/' . $this->thumbnails->thumbCacheFilename($file->id, self::THUMB_SIZE);
    }

    public function videoPath(Share $share, File $file): string
    {
        return $this->videoDir($share) . '/' . $file->id . '.mp4';
    }

    /**
     * Make the file's previews from $sourcePath, record the outcome in
     * preview_status and return whether it worked.
     */
    public function generate(Share $share, File $file, string $sourcePath): bool
    {
        $kind = $this->kindFor($file);
        $ok = false;

        try {
            if ($kind === self::KIND_VIDEO) {
                $ok = $this->generateVideo($share, $file, $sourcePath);
            } elseif ($kind === self::KIND_IMAGE) {
                $ok = $this->generateThumb($share, $file, $sourcePath, $file->type);
            }
        } catch (Throwable $e) {
            Log::warning('Share preview generation failed', [
                'share_id' => $share->id,
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
            $ok = false;
        }

        if (!$ok) {
            $this->deleteFor($share, $file);
            $file->duration_seconds = null;
        }

        $file->preview_status = $ok ? 'ready' : 'failed';
        $file->save();

        return $ok;
    }

    public function deleteFor(Share $share, File $file): void
    {
        $video = $this->videoPath($share, $file);
        foreach ([$this->thumbPath($share, $file), $video, $video . '.part'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Copy a share's previews to a clone. $fileIdMap maps old file ids to new ones.
     */
    public function copyAll(Share $from, Share $to, array $fileIdMap): void
    {
        foreach ($fileIdMap as $oldId => $newId) {
            $pairs = [
                [
                    $this->thumbDir($from) . '/' . $this->thumbnails->thumbCacheFilename((int) $oldId, self::THUMB_SIZE),
                    $this->thumbDir($to) . '/' . $this->thumbnails->thumbCacheFilename((int) $newId, self::THUMB_SIZE),
                ],
                [
                    $this->videoDir($from) . '/' . (int) $oldId . '.mp4',
                    $this->videoDir($to) . '/' . (int) $newId . '.mp4',
                ],
            ];

            foreach ($pairs as [$source, $dest]) {
                if (!is_file($source)) {
                    continue;
                }
                $this->ensureDir(dirname($dest));
                copy($source, $dest);
            }
        }
    }

    public function deleteAllFor(Share $share): void
    {
        foreach ([$this->thumbDir($share), $this->videoDir($share)] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            @rmdir($dir);
        }
    }

    private function thumbDir(Share $share): string
    {
        return storage_path('app/shares/thumbs/' . $share->id);
    }

    private function videoDir(Share $share): string
    {
        return storage_path('app/shares/previews/' . $share->id);
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    private function generateThumb(Share $share, File $file, string $sourcePath, string $type): bool
    {
        $dest = $this->thumbPath($share, $file);
        $this->ensureDir(dirname($dest));
        // ThumbnailService reports success by checking that the thumb exists,
        // so a stale one would hide a failed regeneration.
        if (is_file($dest)) {
            unlink($dest);
        }

        return $this->thumbnails->generateThumbnailFromPath(
            $sourcePath,
            $dest,
            $type,
            $file->name,
            $this->thumbnails->resolveWidth(self::THUMB_SIZE)
        );
    }

    private function generateVideo(Share $share, File $file, string $sourcePath): bool
    {
        $dest = $this->videoPath($share, $file);
        $part = $dest . '.part';
        $this->ensureDir(dirname($dest));

        $transcode = new Process($this->transcodeCommand($sourcePath, $part));
        $transcode->setTimeout(null);
        $transcode->run();

        if (!$transcode->isSuccessful() || !is_file($part) || filesize($part) === 0) {
            Log::warning('Share preview transcode failed', [
                'share_id' => $share->id,
                'file_id' => $file->id,
                'error' => trim($transcode->getErrorOutput()),
            ]);
            return false;
        }

        rename($part, $dest);

        $file->duration_seconds = $this->probeDuration($dest);

        // ThumbnailService picks its ffmpeg frame-grab path by MIME type, so
        // videos recognised only by extension are passed as video/mp4.
        $thumbType = in_array($file->type, ThumbnailService::THUMB_VIDEO_TYPES, true) ? $file->type : 'video/mp4';

        return $this->generateThumb($share, $file, $sourcePath, $thumbType);
    }

    /**
     * The ffmpeg command that makes a video's MP4 preview. It runs at low
     * priority with a capped thread count so a long transcode leaves CPU for
     * the web server and the rest of the host (Plex, Frigate).
     *
     * The output is always 8-bit 4:2:0: phones and cameras record 10-bit and
     * 4:2:2 (HEVC, ProRes, D-Log), which the High profile can't hold and many
     * browsers can't play.
     */
    public function transcodeCommand(string $sourcePath, string $destPath): array
    {
        $threads = max(1, (int) config('queue.connections.previews.ffmpeg_threads', 4));

        return [
            'nice', '-n', '10',
            'ffmpeg', '-v', 'error', '-y',
            '-i', $sourcePath,
            '-map', '0:v:0', '-map', '0:a:0?',
            '-c:v', 'libx264', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-preset', 'veryfast', '-crf', '23',
            '-threads', (string) $threads,
            '-vf', "scale='min(1920,iw)':'min(1080,ih)':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2",
            '-c:a', 'aac', '-b:a', '128k',
            '-movflags', '+faststart',
            '-f', 'mp4',
            $destPath,
        ];
    }

    private function probeDuration(string $path): ?float
    {
        $probe = new Process([
            'ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path,
        ]);
        $probe->setTimeout(null);
        $probe->run();

        $output = trim($probe->getOutput());

        return $probe->isSuccessful() && is_numeric($output) ? (float) $output : null;
    }
}
