<?php

namespace Tests\Feature;

use App\Models\Download;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\SharePreviewService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The gallery's thumb and video routes are public but signed. Browsing them
 * must never count as a download, and they stop working once the share does.
 */
class ShareGalleryRoutesTest extends TestCase
{
    use RefreshDatabase;

    private Share $share;
    private File $jpeg;
    private File $mp4;
    private File $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->share)) {
            Fs::deleteDirectory(storage_path('app/shares/thumbs/' . $this->share->id));
            Fs::deleteDirectory(storage_path('app/shares/previews/' . $this->share->id));
        }
        parent::tearDown();
    }

    private function makeShare(?string $password = null, string $previewStatus = 'ready'): Share
    {
        $owner = User::createAccount([
            'name' => 'Gallery Owner',
            'email' => 'gallery' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Wedding',
            'path' => 'test/' . $owner->id . '/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 300,
            'file_count' => 3,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'password' => $password ? Hash::make($password) : null,
        ]);

        $make = fn (string $name, string $type, ?float $duration = null) => File::create([
            'name' => $name,
            'original_name' => $name,
            'size' => 100,
            'type' => $type,
            'share_id' => $this->share->id,
            'full_path' => '',
            'preview_status' => $previewStatus,
            'duration_seconds' => $duration,
        ]);

        $this->jpeg = $make('photo.jpg', 'image/jpeg');
        $this->mp4 = $make('clip.mp4', 'video/mp4', 12.5);
        $this->pdf = $make('notes.pdf', 'application/pdf');
        $this->pdf->forceFill(['preview_status' => 'none'])->save();

        $previews = app(SharePreviewService::class);
        $thumb = $previews->thumbPath($this->share, $this->jpeg);
        Fs::ensureDirectoryExists(dirname($thumb));
        file_put_contents($thumb, 'webp-bytes');
        $video = $previews->videoPath($this->share, $this->mp4);
        Fs::ensureDirectoryExists(dirname($video));
        file_put_contents($video, str_repeat('v', 1000));

        return $this->share;
    }

    private function filePayload(array $share, File $file): array
    {
        return collect($share['files'])->firstWhere('id', $file->id);
    }

    private function sharePayload(): array
    {
        return $this->getJson("/api/shares/{$this->share->long_id}")->assertOk()->json('data.share');
    }

    public function test_payload_has_gallery_and_signed_urls(): void
    {
        $this->makeShare();
        $share = $this->sharePayload();

        $this->assertTrue($share['has_gallery']);

        $jpeg = $this->filePayload($share, $this->jpeg)['preview'];
        $this->assertSame('image', $jpeg['kind']);
        $this->assertSame('ready', $jpeg['status']);
        $this->assertStringContainsString('signature=', $jpeg['thumb_url']);
        $this->assertStringContainsString('expires=', $jpeg['thumb_url']);
        $this->assertNull($jpeg['video_url']);
        // Relative, so a proxy that changes scheme or host can't break the signature.
        $this->assertStringStartsWith("/api/shares/{$this->share->long_id}/gallery/{$this->jpeg->id}/thumb?", $jpeg['thumb_url']);

        $mp4 = $this->filePayload($share, $this->mp4)['preview'];
        $this->assertSame('video', $mp4['kind']);
        $this->assertStringContainsString('signature=', $mp4['thumb_url']);
        $this->assertStringContainsString('signature=', $mp4['video_url']);
        $this->assertEquals(12.5, $mp4['duration_seconds']);

        $this->assertNull($this->filePayload($share, $this->pdf)['preview']);
    }

    public function test_pending_preview_has_status_but_no_urls(): void
    {
        $this->makeShare(previewStatus: 'pending');
        $share = $this->sharePayload();

        $this->assertTrue($share['has_gallery']);
        $jpeg = $this->filePayload($share, $this->jpeg)['preview'];
        $this->assertSame('pending', $jpeg['status']);
        $this->assertNull($jpeg['thumb_url']);
        $this->assertNull($jpeg['video_url']);
    }

    public function test_old_share_has_no_gallery(): void
    {
        $this->makeShare(previewStatus: 'none');

        $this->assertFalse($this->sharePayload()['has_gallery']);
    }

    public function test_locked_share_payload_has_no_urls(): void
    {
        $this->makeShare('hunter2');

        $body = $this->getJson("/api/shares/{$this->share->long_id}")->assertOk()->getContent();

        $this->assertStringNotContainsString('gallery/', $body);
        $this->assertStringNotContainsString('gallery\/', $body);
    }

    public function test_thumb_does_not_count_download(): void
    {
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->jpeg)['preview']['thumb_url'];

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');

        $this->assertSame(0, (int) $this->share->fresh()->download_count);
        $this->assertSame(0, Download::count());
    }

    public function test_video_supports_range(): void
    {
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->mp4)['preview']['video_url'];

        $this->get($url, ['Range' => 'bytes=0-99'])
            ->assertStatus(206)
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Length', '100');

        $this->assertSame(0, (int) $this->share->fresh()->download_count);
    }

    public function test_unsigned_or_tampered_url_rejected(): void
    {
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->jpeg)['preview']['thumb_url'];

        $unsigned = preg_replace('/[?&]signature=[^&]*/', '', $url);
        $this->get($unsigned)->assertStatus(403);

        $tampered = str_replace("/gallery/{$this->jpeg->id}/", "/gallery/{$this->mp4->id}/", $url);
        $this->assertNotSame($url, $tampered);
        $this->get($tampered)->assertStatus(403);
    }

    public function test_signed_url_for_a_file_outside_the_share_is_not_found(): void
    {
        $this->makeShare();
        $otherFileId = $this->jpeg->id;
        $this->makeShare();

        // A valid signature, so only the ownership check can refuse it.
        $signed = URL::temporarySignedRoute('shares.gallery.thumb', now()->addHour(), [
            'share' => $this->share->long_id,
            'file' => $otherFileId,
        ], absolute: false);

        $this->get($signed)->assertNotFound();
    }

    public function test_signed_url_stops_working_when_share_expires(): void
    {
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->jpeg)['preview']['thumb_url'];
        $this->get($url)->assertOk();

        $this->share->forceFill(['expires_at' => Carbon::now()->subMinute()])->save();
        $this->get($url)->assertStatus(410);

        $this->share->forceFill(['expires_at' => Carbon::now()->addDay(), 'download_limit' => 1, 'download_count' => 1])->save();
        $this->get($url)->assertStatus(410);

        $this->share->forceFill(['download_limit' => null, 'status' => 'deleted'])->save();
        $this->get($url)->assertNotFound();
    }

    public function test_gallery_responses_are_privately_cached(): void
    {
        $this->makeShare();
        $share = $this->sharePayload();

        foreach ([
            $this->filePayload($share, $this->jpeg)['preview']['thumb_url'],
            $this->filePayload($share, $this->mp4)['preview']['video_url'],
        ] as $url) {
            $cache = $this->get($url)->assertOk()->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cache);
            $this->assertStringNotContainsString('public', $cache);
            $this->assertMatchesRegularExpression('/max-age=(\d+)/', $cache);
            preg_match('/max-age=(\d+)/', $cache, $m);
            $this->assertLessThanOrEqual(3600, (int) $m[1]);
        }
    }

    public function test_signed_url_expires_12_hours_after_the_next_hour_boundary(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:17:42'));
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->jpeg)['preview']['thumb_url'];

        $this->assertStringContainsString('expires=' . Carbon::parse('2026-12-05 23:00:00')->getTimestamp(), $url);

        $this->travelTo(Carbon::parse('2026-12-05 22:59:59'));
        $this->get($url)->assertOk();

        $this->travelTo(Carbon::parse('2026-12-05 23:00:01'));
        $this->get($url)->assertStatus(403);
    }

    public function test_signed_urls_are_stable_within_the_hour(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00:05'));
        $this->makeShare();
        $first = $this->filePayload($this->sharePayload(), $this->jpeg)['preview'];

        $this->travelTo(Carbon::parse('2026-12-05 10:59:58'));
        $again = $this->filePayload($this->sharePayload(), $this->jpeg)['preview'];
        $this->assertSame($first['thumb_url'], $again['thumb_url']);

        $this->travelTo(Carbon::parse('2026-12-05 11:00:01'));
        $later = $this->filePayload($this->sharePayload(), $this->jpeg)['preview'];
        $this->assertNotSame($first['thumb_url'], $later['thumb_url']);
    }

    public function test_cache_max_age_never_outlives_the_url(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:30:00'));
        $this->makeShare();
        $url = $this->filePayload($this->sharePayload(), $this->jpeg)['preview']['thumb_url'];

        // 25 minutes before the URL expires at 23:00.
        $this->travelTo(Carbon::parse('2026-12-05 22:35:00'));
        $cache = $this->get($url)->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('max-age=1500', $cache);
    }
}
