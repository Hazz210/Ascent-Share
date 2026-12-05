<?php

namespace Tests\Feature;

use App\Jobs\CreateShareZip;
use App\Jobs\GenerateSharePreviews;
use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\SharePreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Previews stay in step with the share when files are added, replaced,
 * cloned or deleted. PREVIEWS_QUEUE_DRIVER=sync under phpunit, so the
 * preview job runs inline unless a test fakes the queue.
 */
class SharePreviewLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /** @var Share[] */
    private array $shares = [];

    protected function tearDown(): void
    {
        $service = new SharePreviewService();
        foreach (Share::all()->merge($this->shares) as $share) {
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

    private function jpeg(int $red = 40): string
    {
        ob_start();
        $image = imagecreatetruecolor(400, 300);
        imagefill($image, 0, 0, imagecolorallocate($image, $red, 120, 200));
        imagejpeg($image);
        imagedestroy($image);

        return ob_get_clean();
    }

    /**
     * A share with real files on disk. $files maps file name => [content, MIME type].
     */
    private function makeShare(User $owner, array $files, string $status = 'pending'): Share
    {
        $longId = 'share-' . Str::random(8);
        $path = $owner->id . '/' . $longId;

        $share = Share::create([
            'user_id' => $owner->id,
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
            'status' => $status,
        ]);
        $this->shares[] = $share;

        $dir = $this->folder($share);
        mkdir($dir, 0755, true);
        foreach ($files as $name => [$content, $type]) {
            file_put_contents($dir . '/' . $name, $content);
            File::create([
                'name' => $name,
                'original_name' => $name,
                'size' => strlen($content),
                'type' => $type,
                'share_id' => $share->id,
                'full_path' => null,
            ]);
        }

        return $share;
    }

    /** A completed upload session with its file in the uploads folder. */
    private function makeUpload(User $user, string $name, string $content, string $type): string
    {
        $uploadId = Str::random(16);
        $tempPath = 'uploads/' . $uploadId;
        if (!is_dir(storage_path('app/uploads'))) {
            mkdir(storage_path('app/uploads'), 0755, true);
        }
        file_put_contents(storage_path('app/' . $tempPath), $content);

        $file = File::create([
            'name' => $name,
            'size' => strlen($content),
            'type' => $type,
            'share_id' => null,
            'temp_path' => $tempPath,
            'full_path' => null,
        ]);

        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => $name,
            'filesize' => strlen($content),
            'filetype' => $type,
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    private function statuses(Share $share): array
    {
        return $share->files()->orderBy('name')->pluck('preview_status', 'name')->all();
    }

    public function test_previews_job_skips_delete_when_zip_missing(): void
    {
        Queue::fake();
        $share = $this->makeShare(User::factory()->create(), [
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        Queue::assertPushedOn('previews', GenerateSharePreviews::class);
        unlink($this->folder($share) . '.zip');

        (new GenerateSharePreviews($share->fresh()))->handle(app(SharePreviewService::class));

        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryExists($this->folder($share));
    }

    public function test_adding_files_previews_old_and_new_files(): void
    {
        // A share zipped before previews existed: only the zip is left on
        // disk and its photos have no previews.
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, [
            'a.jpg' => [$this->jpeg(10), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(20), 'image/jpeg'],
        ], 'ready');
        $dir = $this->folder($share);
        $zip = new ZipArchive();
        $zip->open($dir . '.zip', ZipArchive::CREATE);
        $zip->addFile($dir . '/a.jpg', 'a.jpg');
        $zip->addFile($dir . '/b.jpg', 'b.jpg');
        $zip->close();
        $this->removeTree($dir);
        $this->assertSame(['a.jpg' => 'none', 'b.jpg' => 'none'], $this->statuses($share));

        $upload = $this->makeUpload($owner, 'c.jpg', $this->jpeg(30), 'image/jpeg');
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertOk();

        $share->refresh();
        $this->assertSame('ready', $share->status);
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready', 'c.jpg' => 'ready'], $this->statuses($share));
        $service = app(SharePreviewService::class);
        foreach ($share->files as $file) {
            $this->assertFileExists($service->thumbPath($share, $file));
        }
        $this->assertFileExists($dir . '.zip');
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_adding_a_file_with_the_same_name_drops_the_old_preview(): void
    {
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, [
            'a.jpg' => [$this->jpeg(10), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(20), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $service = app(SharePreviewService::class);
        $oldA = $share->files()->where('name', 'a.jpg')->first();
        $oldThumb = $service->thumbPath($share, $oldA);
        $this->assertFileExists($oldThumb);

        $upload = $this->makeUpload($owner, 'a.jpg', $this->jpeg(90), 'image/jpeg');
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertOk();

        $this->assertFileDoesNotExist($oldThumb);
        $newA = $share->files()->where('name', 'a.jpg')->first();
        $this->assertNotSame($oldA->id, $newA->id);
        $this->assertSame('ready', $newA->preview_status);
        $this->assertFileExists($service->thumbPath($share, $newA));
    }

    public function test_replacing_single_file_swaps_preview(): void
    {
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, ['a.jpg' => [$this->jpeg(10), 'image/jpeg']]);
        (new CreateShareZip($share))->handle();
        $service = app(SharePreviewService::class);
        $oldFile = $share->files()->first();
        $oldThumb = $service->thumbPath($share, $oldFile);
        $this->assertSame('ready', $oldFile->preview_status);
        $this->assertFileExists($oldThumb);

        $upload = $this->makeUpload($owner, 'b.jpg', $this->jpeg(90), 'image/jpeg');
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/replace-file", ['uploadIds' => [$upload]])
            ->assertOk();

        $this->assertFileDoesNotExist($oldThumb);
        $newFile = $share->files()->first();
        $this->assertSame('b.jpg', $newFile->name);
        $this->assertSame('ready', $newFile->preview_status);
        $this->assertFileExists($service->thumbPath($share, $newFile));
        $this->assertFileExists($this->folder($share) . '/b.jpg');
    }

    public function test_clone_copies_previews(): void
    {
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, [
            'a.jpg' => [$this->jpeg(10), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(20), 'image/jpeg'],
            'c.pdf' => ['%PDF-1.4 c', 'application/pdf'],
        ]);
        (new CreateShareZip($share))->handle();
        $share->files()->where('name', 'b.jpg')->update(['duration_seconds' => 4.5]);
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready', 'c.pdf' => 'none'], $this->statuses($share));

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/clone")
            ->assertOk();

        $clone = Share::findOrFail($response->json('data.share.id'));
        $this->shares[] = $clone;
        $this->assertSame($this->statuses($share), $this->statuses($clone));
        $this->assertSame(4.5, $clone->files()->where('name', 'b.jpg')->first()->duration_seconds);
        $service = app(SharePreviewService::class);
        foreach ($clone->files()->where('preview_status', 'ready')->get() as $file) {
            $this->assertFileExists($service->thumbPath($clone, $file));
        }
    }

    public function test_clone_makes_previews_the_original_has_not_finished(): void
    {
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, [
            'a.jpg' => [$this->jpeg(10), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(20), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $this->assertDirectoryDoesNotExist($this->folder($share));
        // b.jpg's preview is still being made for the original.
        $service = app(SharePreviewService::class);
        $pending = $share->files()->where('name', 'b.jpg')->first();
        unlink($service->thumbPath($share, $pending));
        $pending->update(['preview_status' => 'pending']);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/clone")
            ->assertOk();

        $clone = Share::findOrFail($response->json('data.share.id'));
        $this->shares[] = $clone;
        $this->assertSame('ready', $clone->status);
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($clone));
        foreach ($clone->files as $file) {
            $this->assertFileExists($service->thumbPath($clone, $file));
        }
        $this->assertFileExists($this->folder($clone) . '.zip');
        // The original's folder, restored for the clone, is dropped again
        // once its own missing preview is made.
        $this->assertSame(['a.jpg' => 'ready', 'b.jpg' => 'ready'], $this->statuses($share));
        $this->assertDirectoryDoesNotExist($this->folder($share));
    }

    public function test_clone_waits_for_the_previews_lock(): void
    {
        $owner = User::factory()->create();
        $share = $this->makeShare($owner, [
            'a.jpg' => [$this->jpeg(10), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(20), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $lock = Cache::lock(GenerateSharePreviews::lockName($share), 60);
        $this->assertTrue($lock->get());
        config(['queue.connections.previews.lock_wait' => 0]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/clone")
            ->assertStatus(409);

        $this->assertSame(1, Share::count());
        $lock->release();
    }

    public function test_clean_files_removes_previews(): void
    {
        $share = $this->makeShare(User::factory()->create(), [
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $thumbs = storage_path('app/shares/thumbs/' . $share->id);
        $previews = storage_path('app/shares/previews/' . $share->id);
        $this->assertDirectoryExists($thumbs);
        mkdir($previews, 0755, true);
        file_put_contents($previews . '/1.mp4', 'video');

        $this->assertTrue($share->fresh()->cleanFiles(true));

        $this->assertDirectoryDoesNotExist($thumbs);
        $this->assertDirectoryDoesNotExist($previews);
    }

    public function test_zip_stays_ready_when_queueing_previews_throws(): void
    {
        $this->app->instance(SharePreviewService::class, new class extends SharePreviewService {
            public function kindFor(File $file): ?string
            {
                throw new RuntimeException('queue down');
            }
        });
        $share = $this->makeShare(User::factory()->create(), [
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);

        (new CreateShareZip($share))->handle();

        $this->assertSame('ready', $share->fresh()->status);
        $this->assertFileExists($this->folder($share) . '.zip');
        $this->assertDirectoryExists($this->folder($share));
    }

    public function test_failed_skips_folder_delete_while_the_lock_is_held(): void
    {
        Queue::fake();
        $share = $this->makeShare(User::factory()->create(), [
            'a.jpg' => [$this->jpeg(), 'image/jpeg'],
            'b.jpg' => [$this->jpeg(), 'image/jpeg'],
        ]);
        (new CreateShareZip($share))->handle();
        $lock = Cache::lock(GenerateSharePreviews::lockName($share), 60);
        $this->assertTrue($lock->get());

        (new GenerateSharePreviews($share->fresh()))->failed(new RuntimeException('worker died'));

        $this->assertSame(['a.jpg' => 'failed', 'b.jpg' => 'failed'], $this->statuses($share));
        $this->assertDirectoryExists($this->folder($share));
        $lock->release();
    }
}
