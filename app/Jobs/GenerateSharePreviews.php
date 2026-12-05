<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use App\Services\SharePreviewService;
use App\Utils\PathGuard;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZipArchive;

/**
 * Makes the gallery previews for a share's photos and videos on the
 * dedicated `previews` queue, so long video transcodes don't hold up
 * uploads, emails and zips on the default queue.
 *
 * Previews are made from the loose files, so a multi-file share keeps its
 * folder until this job is done, then drops it as CreateShareZip used to.
 */
class GenerateSharePreviews implements ShouldQueue
{
  use Queueable;

  public const QUEUE = 'previews';

  public $timeout = 0;

  /**
   * A worker restart mid-run leaves the job reserved; the previews
   * connection's retry_after (2h) then hands it out again. Retrying is safe:
   * the job only works on files still marked pending, so it resumes rather
   * than redoing finished previews. After the last try failed() marks what is
   * left as failed.
   */
  public $tries = 3;

  public $deleteWhenMissingModels = true;

  public function __construct(public Share $share)
  {
    $this->onConnection(self::QUEUE);
    $this->onQueue(self::QUEUE);
  }

  /**
   * The per-share lock around anything that restores the loose folder or
   * removes it: this job's folder delete, adding files and cloning.
   */
  public static function lockName(Share $share): string
  {
    return 'share-previews:' . $share->id;
  }

  /**
   * How long a web request may hold the share lock. Restoring a large shoot
   * from its zip can take a long time, and if the lock ran out part way the
   * previews job could drop the half-restored folder. The request releases
   * the lock in a finally block, so this only matters if PHP dies outright.
   */
  public const REQUEST_LOCK_SECONDS = 21600;

  /** How long a holder of the share lock waits for it before giving up. */
  public static function lockWaitSeconds(): int
  {
    return (int) config('queue.connections.previews.lock_wait', 30);
  }

  /**
   * Mark every photo and video without a ready preview as pending and queue
   * the job for them. Does nothing if there are none.
   */
  public static function dispatchFor(Share $share): void
  {
    $service = app(SharePreviewService::class);
    $ids = $share->files()->get()
      ->filter(fn (File $file) => $file->preview_status !== 'ready' && $service->kindFor($file) !== null)
      ->pluck('id');

    if ($ids->isEmpty()) {
      return;
    }

    File::whereIn('id', $ids)->update(['preview_status' => 'pending']);
    static::dispatch($share);
  }

  public function handle(SharePreviewService $service): void
  {
    $this->share->refresh();
    $folder = $this->folder();

    foreach ($this->share->files()->where('preview_status', 'pending')->get() as $file) {
      // The share may be deleted while a long run is under way: stop making
      // previews for it.
      if ($this->shareIsGone()) {
        break;
      }

      $source = is_dir($folder) ? PathGuard::singleShareFile($folder, $file->full_path, $file->name) : null;
      if ($source === null) {
        $file->preview_status = 'failed';
        $file->save();
        continue;
      }
      $service->generate($this->share, $file, $source);
    }

    // Deleting the share removed its previews, but one may have been written
    // since. Its folder and zip went with it, so there is nothing else to do.
    if ($this->shareIsGone()) {
      $service->deleteAllFor($this->share);
      return;
    }

    // Adding files or cloning may be restoring the folder right now, so the
    // check and delete run under the share lock. If it stays busy, keep the
    // folder: CreateShareZip or a later preview run will tidy it up.
    $lock = Cache::lock(self::lockName($this->share), 300);
    try {
      $lock->block(self::lockWaitSeconds());
    } catch (LockTimeoutException $e) {
      Log::warning('Share previews lock held, keeping the folder after making previews', ['share_id' => $this->share->id]);
      return;
    }

    try {
      $this->removeFolderIfZipped();
    } finally {
      $lock->release();
    }
  }

  public function failed(?Throwable $exception): void
  {
    $this->share->refresh();
    $this->share->files()->where('preview_status', 'pending')->update(['preview_status' => 'failed']);

    // Another job or an add-files request may be using the folder.
    $lock = Cache::lock(self::lockName($this->share), 300);
    if (!$lock->get()) {
      Log::warning('Share previews lock held, keeping the folder after a failed preview job', ['share_id' => $this->share->id]);
      return;
    }

    try {
      $this->removeFolderIfZipped();
    } finally {
      $lock->release();
    }
  }

  private function folder(): string
  {
    return storage_path('app/shares/' . trim((string) $this->share->path, '/'));
  }

  /**
   * Once the zip holds everything, drop the loose copies to keep disk use at
   * one copy per share. Single-file shares are served from their folder, so
   * they keep it.
   */
  private function removeFolderIfZipped(): void
  {
    // Re-read under the lock: adding files sets the share back to pending.
    $this->share->refresh();
    $folder = $this->folder();
    if ($this->share->file_count <= 1 || !is_file($folder . '.zip') || $this->share->status !== 'ready') {
      return;
    }

    // Files added while this job ran are pending for the next run, which
    // still needs the folder; that run drops it once it is done.
    if ($this->share->files()->where('preview_status', 'pending')->exists()) {
      return;
    }

    // Last check before deleting the only loose copy: the zip must hold at
    // least as many files as the share has. If not (a restore or rezip is
    // still going on), keep the folder.
    $fileRows = $this->share->files()->count();
    $zipped = self::zipFileCount($folder . '.zip');
    if ($zipped === null || $zipped < $fileRows) {
      Log::warning('Share zip holds fewer files than the share, keeping the folder', [
        'share_id' => $this->share->id,
        'zip_files' => $zipped,
        'share_files' => $fileRows,
      ]);
      return;
    }

    CreateShareZip::removeSourceFolder($this->share, $folder);
    RecalculatePhysicalStorage::dispatch();
  }

  private function shareIsGone(): bool
  {
    $fresh = $this->share->fresh();
    if ($fresh === null) {
      return true;
    }
    $this->share->setRawAttributes($fresh->getAttributes(), true);

    return $this->share->isGone();
  }

  /** The number of files (not folders) in a zip, or null if it can't be read. */
  private static function zipFileCount(string $zipPath): ?int
  {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
      return null;
    }

    $count = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $name = $zip->getNameIndex($i);
      if ($name !== false && !str_ends_with($name, '/')) {
        $count++;
      }
    }
    $zip->close();

    return $count;
  }
}
