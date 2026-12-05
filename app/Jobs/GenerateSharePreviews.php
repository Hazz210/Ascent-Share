<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use App\Services\SharePreviewService;
use App\Utils\PathGuard;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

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

  public $tries = 1;

  // tries = 1 alone would fail a job released while the lock is held on its
  // next pickup. retryUntil lets those releases through for a day, and
  // maxExceptions still fails the job on its first exception.
  public $maxExceptions = 1;

  public $deleteWhenMissingModels = true;

  public function __construct(public Share $share)
  {
    $this->onConnection(self::QUEUE);
    $this->onQueue(self::QUEUE);
  }

  public static function lockName(Share $share): string
  {
    return 'share-previews:' . $share->id;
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

  public function retryUntil(): DateTimeInterface
  {
    return now()->addDay();
  }

  public function handle(SharePreviewService $service): void
  {
    $lock = Cache::lock(self::lockName($this->share), 86400);
    if (!$lock->get()) {
      $this->release(60);
      return;
    }

    try {
      $this->share->refresh();
      $folder = $this->folder();

      foreach ($this->share->files()->where('preview_status', 'pending')->get() as $file) {
        $source = is_dir($folder) ? PathGuard::singleShareFile($folder, $file->full_path, $file->name) : null;
        if ($source === null) {
          $file->preview_status = 'failed';
          $file->save();
          continue;
        }
        $service->generate($this->share, $file, $source);
      }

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
    $lock = Cache::lock(self::lockName($this->share), 86400);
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
    $folder = $this->folder();
    if ($this->share->file_count > 1 && is_file($folder . '.zip') && $this->share->status === 'ready') {
      CreateShareZip::removeSourceFolder($this->share, $folder);
      RecalculatePhysicalStorage::dispatch();
    }
  }
}
