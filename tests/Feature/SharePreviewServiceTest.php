<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\SharePreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SharePreviewServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** @var Share[] */
    private array $shares = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/share-preview-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $service = new SharePreviewService();
        foreach ($this->shares as $share) {
            $service->deleteAllFor($share);
        }

        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);

        parent::tearDown();
    }

    private function makeShare(): Share
    {
        $user = User::factory()->create();
        $longId = 'share-' . Str::random(8);

        $share = Share::create([
            'user_id' => $user->id,
            'name' => 'Gallery',
            'description' => '',
            'path' => $user->id . '/' . $longId,
            'long_id' => $longId,
            'size' => 0,
            'file_count' => 0,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => now()->addDays(30),
            'status' => 'ready',
        ]);

        $this->shares[] = $share;

        return $share;
    }

    private function makeFile(Share $share, string $name, string $type): File
    {
        return File::create([
            'name' => $name,
            'original_name' => $name,
            'size' => 1,
            'type' => $type,
            'share_id' => $share->id,
        ]);
    }

    private function requireFfmpeg(): void
    {
        if (!trim((string) shell_exec('command -v ffmpeg 2>/dev/null'))) {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
    }

    private function ffmpeg(array $args): void
    {
        $process = new Process(['ffmpeg', '-v', 'error', '-y', ...$args]);
        $process->setTimeout(null);
        $process->mustRun();
    }

    private function makeJpeg(int $width, int $height): string
    {
        $path = $this->dir . '/photo.jpg';
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 40, 40));
        imagejpeg($image, $path);
        imagedestroy($image);

        return $path;
    }

    public function test_kind_for_classifies_files(): void
    {
        $share = $this->makeShare();
        $service = new SharePreviewService();

        $this->assertSame('image', $service->kindFor($this->makeFile($share, 'photo.jpg', 'image/jpeg')));
        $this->assertSame('image', $service->kindFor($this->makeFile($share, 'IMG.HEIC', 'application/octet-stream')));
        $this->assertSame('video', $service->kindFor($this->makeFile($share, 'clip.MOV', 'video/quicktime')));
        $this->assertNull($service->kindFor($this->makeFile($share, 'doc.pdf', 'application/pdf')));
        $this->assertNull($service->kindFor($this->makeFile($share, 'song.mp3', 'audio/mpeg')));
    }

    public function test_generates_image_thumb(): void
    {
        $share = $this->makeShare();
        $file = $this->makeFile($share, 'photo.jpg', 'image/jpeg');
        $service = new SharePreviewService();

        $this->assertTrue($service->generate($share, $file, $this->makeJpeg(1600, 900)));

        $thumb = $service->thumbPath($share, $file);
        $this->assertFileExists($thumb);
        $this->assertSame(600, getimagesize($thumb)[0]);
        $this->assertSame('ready', $file->fresh()->preview_status);
    }

    public function test_generates_video_preview_and_duration(): void
    {
        $this->requireFfmpeg();

        $source = $this->dir . '/clip.mp4';
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc=size=2560x1440:rate=25',
            '-f', 'lavfi', '-i', 'sine',
            '-t', '3', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $source,
        ]);

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'clip.mp4', 'video/mp4');
        $service = new SharePreviewService();

        $this->assertTrue($service->generate($share, $file, $source));

        $video = $service->videoPath($share, $file);
        $this->assertFileExists($video);

        $probe = new Process([
            'ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=height', '-of', 'csv=p=0', $video,
        ]);
        $probe->mustRun();
        $this->assertSame('1080', trim($probe->getOutput()));

        $file->refresh();
        $this->assertSame('ready', $file->preview_status);
        $this->assertGreaterThanOrEqual(2.9, $file->duration_seconds);
        $this->assertLessThanOrEqual(3.1, $file->duration_seconds);
        $this->assertFileExists($service->thumbPath($share, $file));
    }

    public function test_video_without_audio_still_transcodes(): void
    {
        $this->requireFfmpeg();

        $source = $this->dir . '/silent.mp4';
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc=size=640x360:rate=25',
            '-t', '2', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $source,
        ]);

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'silent.mp4', 'video/mp4');
        $service = new SharePreviewService();

        $this->assertTrue($service->generate($share, $file, $source));
        $this->assertFileExists($service->videoPath($share, $file));
    }

    private function probeVideo(string $path): string
    {
        $probe = new Process([
            'ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=codec_name,pix_fmt', '-of', 'default=nw=1', $path,
        ]);
        $probe->mustRun();

        return trim($probe->getOutput());
    }

    /**
     * Cameras and phones record 10-bit and 4:2:2 video (iPhone HEVC, ProRes,
     * Sony/Canon 10-bit, D-Log), which libx264's High profile rejects unless
     * the preview is converted to 8-bit 4:2:0.
     */
    public function test_ten_bit_422_prores_transcodes_to_8_bit_420(): void
    {
        $this->requireFfmpeg();

        $source = $this->dir . '/prores.mov';
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc=size=1280x720:rate=25',
            '-t', '2', '-c:v', 'prores_ks', '-profile:v', '3', '-pix_fmt', 'yuv422p10le',
            $source,
        ]);

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'prores.mov', 'video/quicktime');
        $service = new SharePreviewService();

        $this->assertTrue($service->generate($share, $file, $source));
        $this->assertSame('ready', $file->fresh()->preview_status);
        $this->assertSame("codec_name=h264\npix_fmt=yuv420p", $this->probeVideo($service->videoPath($share, $file)));
    }

    public function test_ten_bit_hevc_transcodes_to_8_bit_420(): void
    {
        $this->requireFfmpeg();

        $source = $this->dir . '/hevc10.mov';
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc=size=1280x720:rate=25',
            '-t', '2', '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p10le', '-tag:v', 'hvc1',
            $source,
        ]);

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'hevc10.mov', 'video/quicktime');
        $service = new SharePreviewService();

        $this->assertTrue($service->generate($share, $file, $source));
        $this->assertSame('ready', $file->fresh()->preview_status);
        $this->assertSame("codec_name=h264\npix_fmt=yuv420p", $this->probeVideo($service->videoPath($share, $file)));
    }

    public function test_transcode_runs_niced_with_capped_threads(): void
    {
        $service = new SharePreviewService();

        $this->assertSame(4, config('queue.connections.previews.ffmpeg_threads'));
        $command = $service->transcodeCommand('/in.mov', '/out.mp4');
        $this->assertSame(['nice', '-n', '10', 'ffmpeg'], array_slice($command, 0, 4));
        $threads = array_search('-threads', $command, true);
        $this->assertNotFalse($threads);
        $this->assertSame('4', $command[$threads + 1]);
        $pixFmt = array_search('-pix_fmt', $command, true);
        $this->assertSame('yuv420p', $command[$pixFmt + 1]);

        config(['queue.connections.previews.ffmpeg_threads' => 2]);
        $command = $service->transcodeCommand('/in.mov', '/out.mp4');
        $this->assertSame('2', $command[array_search('-threads', $command, true) + 1]);
    }

    public function test_bad_video_marks_failed(): void
    {
        $source = $this->dir . '/x.mp4';
        file_put_contents($source, random_bytes(1024));

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'x.mp4', 'video/mp4');
        $service = new SharePreviewService();

        $this->assertFalse($service->generate($share, $file, $source));
        $this->assertSame('failed', $file->fresh()->preview_status);

        $video = $service->videoPath($share, $file);
        $this->assertFileDoesNotExist($video);
        $this->assertFileDoesNotExist($video . '.part');
    }

    public function test_failure_clears_old_duration(): void
    {
        $source = $this->dir . '/x.mp4';
        file_put_contents($source, random_bytes(1024));

        $share = $this->makeShare();
        $file = $this->makeFile($share, 'x.mp4', 'video/mp4');
        $file->duration_seconds = 12.5;
        $file->save();

        $this->assertFalse((new SharePreviewService())->generate($share, $file, $source));
        $this->assertNull($file->fresh()->duration_seconds);
    }

    public function test_stale_thumb_does_not_hide_a_failed_regeneration(): void
    {
        $share = $this->makeShare();
        $file = $this->makeFile($share, 'IMG.heic', 'image/heic');
        $service = new SharePreviewService();

        // A thumb left over from an earlier run.
        $thumb = $service->thumbPath($share, $file);
        mkdir(dirname($thumb), 0755, true);
        file_put_contents($thumb, 'stale');

        // The HEIC converters fail quietly on this, writing nothing.
        $broken = $this->dir . '/IMG.heic';
        file_put_contents($broken, 'not a heic');

        $this->assertFalse($service->generate($share, $file, $broken));
        $this->assertSame('failed', $file->fresh()->preview_status);
        $this->assertFileDoesNotExist($thumb);
    }

    public function test_copy_and_delete_all(): void
    {
        $this->requireFfmpeg();

        $source = $this->dir . '/clip.mp4';
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc=size=320x240:rate=25',
            '-t', '1', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $source,
        ]);

        $service = new SharePreviewService();

        $from = $this->makeShare();
        $photo = $this->makeFile($from, 'photo.jpg', 'image/jpeg');
        $clip = $this->makeFile($from, 'clip.mp4', 'video/mp4');
        $this->assertTrue($service->generate($from, $photo, $this->makeJpeg(800, 600)));
        $this->assertTrue($service->generate($from, $clip, $source));

        $to = $this->makeShare();
        $newPhoto = $this->makeFile($to, 'photo.jpg', 'image/jpeg');
        $newClip = $this->makeFile($to, 'clip.mp4', 'video/mp4');

        $service->copyAll($from, $to, [$photo->id => $newPhoto->id, $clip->id => $newClip->id]);

        $this->assertFileExists($service->thumbPath($to, $newPhoto));
        $this->assertFileExists($service->thumbPath($to, $newClip));
        $this->assertFileExists($service->videoPath($to, $newClip));
        // The source share keeps its own copies.
        $this->assertFileExists($service->thumbPath($from, $photo));
        $this->assertFileExists($service->videoPath($from, $clip));

        $service->deleteAllFor($to);

        $this->assertDirectoryDoesNotExist(storage_path('app/shares/thumbs/' . $to->id));
        $this->assertDirectoryDoesNotExist(storage_path('app/shares/previews/' . $to->id));
        $this->assertFileExists($service->thumbPath($from, $photo));
    }
}
