<?php

namespace Tests\Feature;

use App\Jobs\CreateShareZip;
use App\Jobs\GenerateSharePreviews;
use App\Jobs\RecalculatePhysicalStorage;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\SharePreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class GenerateSharePreviewsTest extends TestCase
{
    use RefreshDatabase;

    /** @var Share[] */
    private array $shares = [];

    protected function tearDown(): void
    {
        $service = new SharePreviewService();
        foreach ($this->shares as $share) {
            $service->deleteAllFor($share);
            $dir = $this->folder($share);
            $this->removeTree($dir);
            @unlink($dir . '.zip');
        }

        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function folder(Share $share): string
    {
        return storage_path('app/shares/' . $share->path);
    }

    private function jpeg(): string
    {
        ob_start();
        $image = imagecreatetruecolor(800, 600);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 120, 200));
        imagejpeg($image);
        imagedestroy($image);

        return ob_get_clean();
    }

    /**
     * A pending share with real files on disk. $files maps relative path => [content, MIME type].
     */
    private function makeShare(array $files): Share
    {
        $user = User::factory()->create();
        $longId = 'share-' . Str::random(8);
        $path = $user->id . '/' . $longId;

        $share = Share::create([
            'user_id' => $user->id,
            'name' => 'Gallery',
            'description' => '',
            'path' => $path,
            'long_id' => $longId,
            'size' => 0,
            'file_count' => count($files),
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => now()->addDays(30),
            'status' => 'pending',
        ]);
        $this->shares[] = $share;

        $dir = $this->folder($share);
        foreach ($files as $relative => [$content, $type]) {
            $full = $dir . '/' . $relative;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0755, true);
            }
            file_put_contents($full, $content);
            $folder = trim(dirname($relative), '.');
            File::create([
                'name' => basename($relative),
                'original_name' => basename($relative),
                'size' => strlen($content),
                'type' => $type,
                'share_id' => $share->id,
                'full_path' => $folder !== '' ? $folder : null,
            ]);
        }

        return $share;
    }

    private function statuses(Share $share): array
    {
        return $share->files()->orderBy('name')->pluck('preview_status', 'name')->all();
    }

    private function runJob(Share $share): void
    {
        (new GenerateSharePreviews($share->fresh()))->handle(app(SharePreviewService::class));
    }

    public function test_create_share_zip_dispatches_previews_and_keeps_folder(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'sub/b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);

        (new CreateShareZip($share))->handle();

        $this->assertFileExists($this->folder($share) . '.zip');
        $this->assertDirectoryExists($this->folder($share));
        Queue::assertPushedOn('previews', GenerateSharePreviews::class, function (GenerateSharePreviews $job) use ($share) {
            return $job->connection === 'previews' && $job->share->is($share);
        });
        $this->assertSame(['a.jpg' => 'pending', 'b.jpg' => 'pending'], $this->statuses($share));
    }

    public function test_create_share_zip_marks_previews_pending_before_the_share_turns_ready(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);

        // A previews job still running from before would drop the folder the
        // moment the share is ready with nothing pending.
        $pendingWhenReady = null;
        Share::saved(function (Share $saved) use ($share, &$pendingWhenReady) {
            if ($saved->is($share) && $saved->status === 'ready' && $pendingWhenReady === null) {
                $pendingWhenReady = $saved->files()->where('preview_status', 'pending')->count();
            }
        });

        (new CreateShareZip($share))->handle();

        $this->assertSame(2, $pendingWhenReady);
    }

    public function test_job_makes_previews_then_removes_folder(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'sub/b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();

        $this->runJob($share);

        $service = app(SharePreviewService::class);
        foreach ($share->files as $file) {
            $this->assertFileExists($service->thumbPath($share, $file));
        }
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
        $this->assertFileExists($this->folder($share) . '.zip');
        Queue::assertPushed(RecalculatePhysicalStorage::class);
    }

    public function test_one_bad_file_does_not_stop_the_rest(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.mp4' => [random_bytes(2048), 'video/mp4'],
        ]);
        (new CreateShareZip($share))->handle();

        $this->runJob($share);

        $this->assertSame(['a.jpg' => 'ready', 'b.mp4' => 'failed'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
    }

    public function test_single_file_share_keeps_its_file(): void
    {
        Queue::fake();
        $share = $this->makeShare(['only.jpg' => [$this->jpeg(), 'image/jpeg']]);
        (new CreateShareZip($share))->handle();
        Queue::assertPushedOn('previews', GenerateSharePreviews::class);

        $this->runJob($share);

        $this->assertSame(['only.jpg' => 'ready'], $this->statuses($share));
        $this->assertFileExists($this->folder($share) . '/only.jpg');
    }

    public function test_pdf_only_share_dispatches_nothing(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.pdf' => ['%PDF-1.4 a', 'application/pdf'],
            'b.pdf' => ['%PDF-1.4 b', 'application/pdf'],
        ]);

        (new CreateShareZip($share))->handle();

        Queue::assertNotPushed(GenerateSharePreviews::class);
        $this->assertSame(['a.pdf' => 'none', 'b.pdf' => 'none'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
        $this->assertFileExists($this->folder($share) . '.zip');
    }

    public function test_previews_run_inline_on_the_sync_previews_connection(): void
    {
        // phpunit.xml sets PREVIEWS_QUEUE_DRIVER=sync, so without Queue::fake()
        // the whole chain runs inline, as it does for the other jobs.
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.pdf' => ['%PDF-1.4 b', 'application/pdf'],
        ]);

        (new CreateShareZip($share))->handle();

        $this->assertSame('ready', $share->fresh()->status);
        $this->assertSame(['a.jpg' => 'ready', 'b.pdf' => 'none'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
    }

    public function test_dispatch_for_skips_files_already_ready(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        $share->files()->update(['preview_status' => 'ready']);

        GenerateSharePreviews::dispatchFor($share);

        Queue::assertNotPushed(GenerateSharePreviews::class);
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
    }

    public function test_missing_source_file_is_marked_failed(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        unlink($this->folder($share) . '/b.jpg');

        $this->runJob($share);

        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'failed'], $this->statuses($share));
    }

    public function test_folder_is_kept_while_the_share_is_not_ready(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $share->update(['status' => 'pending']);

        $this->runJob($share);

        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryExists($this->folder($share));
    }

    public function test_job_generates_but_keeps_folder_while_the_lock_is_held(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();

        $lock = Cache::lock(GenerateSharePreviews::lockName($share), 60);
        $this->assertTrue($lock->get());

        config(['queue.connections.previews.lock_wait' => 0]);
        $job = (new GenerateSharePreviews($share->fresh()))->withFakeQueueInteractions();
        $job->handle(app(SharePreviewService::class));

        $job->assertNotReleased();
        $service = app(SharePreviewService::class);
        foreach ($share->files as $file) {
            $this->assertFileExists($service->thumbPath($share, $file));
        }
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryExists($this->folder($share));
        $lock->release();
    }

    public function test_job_settings(): void
    {
        $job = new GenerateSharePreviews($this->makeShare([]));

        $this->assertSame(0, $job->timeout);
        // A worker restart mid-run is retried after retry_after; the job only
        // works on pending files, so a retry resumes where it stopped.
        $this->assertSame(3, $job->tries);
        $this->assertSame(7200, config('queue.connections.previews.retry_after'));
        $this->assertSame('previews', $job->connection);
        $this->assertSame('previews', $job->queue);
        // The lock only guards the folder delete, so the job never releases
        // itself and needs no retry window.
        $this->assertFalse(method_exists($job, 'retryUntil'));
        $this->assertSame(30, GenerateSharePreviews::lockWaitSeconds());
        // Requests hold the lock across a restore from the zip, which can be long.
        $this->assertSame(21600, GenerateSharePreviews::REQUEST_LOCK_SECONDS);
    }

    public function test_folder_is_kept_for_files_added_while_a_run_was_going(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $service = app(SharePreviewService::class);

        // Job A has already done a.jpg; b.jpg was added meanwhile and is
        // pending for job B, which is queued behind it. The share is zipped
        // and ready again.
        $a = $share->files()->where('name', 'a.jpg')->first();
        $service->generate($share, $a, $this->folder($share) . '/a.jpg');
        $jobA = new GenerateSharePreviews($share->fresh());
        // Simulate A having fetched its list before b.jpg was added: run only
        // its folder clean-up step.
        (fn () => $this->removeFolderIfZipped())->call($jobA);

        $this->assertDirectoryExists($this->folder($share));
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'pending'], $this->statuses($share));

        // Job B makes b.jpg's preview from the folder, then drops it.
        $this->runJob($share);

        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
        $this->assertFileExists($this->folder($share) . '.zip');
    }

    public function test_folder_is_kept_when_the_zip_holds_fewer_files_than_the_share(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
            'c.pdf' => ['%PDF-1.4 c', 'application/pdf'],
        ]);
        (new CreateShareZip($share))->handle();

        // A zip missing a file (a stale zip during a restore, say).
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->folder($share) . '.zip'));
        $zip->deleteName('c.pdf');
        $zip->close();

        $this->runJob($share);

        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready', 'c.pdf' => 'none'], $this->statuses($share));
        $this->assertDirectoryExists($this->folder($share));
        $this->assertFileExists($this->folder($share) . '/c.pdf');
    }

    public function test_zip_folder_entries_do_not_count_as_files(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'sub/b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();

        // Swap b.jpg for an empty folder entry: two entries, one file.
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->folder($share) . '.zip'));
        $zip->deleteName('sub/b.jpg');
        $zip->addEmptyDir('other');
        $zip->close();

        $this->runJob($share);

        $this->assertDirectoryExists($this->folder($share));
    }

    public function test_share_deleted_mid_run_stops_and_clears_its_previews(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();

        // Delete the share once the first preview is made, as an owner might
        // while a long transcode runs.
        $service = new class extends SharePreviewService {
            public int $made = 0;

            public function generate(Share $share, File $file, string $sourcePath): bool
            {
                $ok = parent::generate($share, $file, $sourcePath);
                $this->made++;
                Share::whereKey($share->id)->update(['status' => 'deleted']);

                return $ok;
            }
        };

        (new GenerateSharePreviews($share->fresh()))->handle($service);

        $this->assertSame(1, $service->made);
        $this->assertDirectoryDoesNotExist(storage_path('app/shares/thumbs/' . $share->id));
        $this->assertSame(1, $share->files()->where('preview_status', 'pending')->count());
    }

    public function test_failed_marks_pending_files_failed_and_removes_folder(): void
    {
        Queue::fake();
        $share = $this->makeShare([
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();

        (new GenerateSharePreviews($share->fresh()))->failed(new RuntimeException('worker died'));

        $this->assertSame(['a.jpg' => 'failed', 'b.jpg' => 'failed'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
    }
}
