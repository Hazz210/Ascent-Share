<?php

namespace Tests\Feature;

use App\Models\Download;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Clients tick files in the gallery and download only those. One request is
 * exactly one counted download, and a rejected request counts nothing.
 */
class DownloadSelectedTest extends TestCase
{
    use RefreshDatabase;

    /** @var string[] */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
        parent::tearDown();
    }

    /**
     * A ready multi-file share whose files live only in its zip, stored at
     * {full_path}/{name} as CreateShareZip does.
     *
     * @param array<int, array{0: string, 1: string, 2: string, 3: string}> $files
     *   [full_path, stored name, original name, contents]
     * @return array{0: Share, 1: File[]}
     */
    private function makeShare(array $files, array $attributes = []): array
    {
        $owner = User::createAccount([
            'name' => 'Selection Owner',
            'email' => 'selection' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $path = 'test/' . $owner->id . '/' . uniqid();
        $zipPath = storage_path('app/shares/' . $path . '.zip');
        @mkdir(dirname($zipPath), 0750, true);
        $this->cleanup[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        foreach ($files as [$fullPath, $name, , $contents]) {
            $zip->addFromString(($fullPath ? $fullPath . '/' : '') . $name, $contents);
        }
        $zip->close();

        $share = Share::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'Wedding / Day',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => 100,
            'file_count' => count($files),
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'password' => null,
        ], $attributes));

        $models = [];
        foreach ($files as [$fullPath, $name, $original, $contents]) {
            $models[] = File::create([
                'name' => $name,
                'original_name' => $original,
                'size' => strlen($contents),
                'type' => 'application/octet-stream',
                'share_id' => $share->id,
                'full_path' => $fullPath,
            ]);
        }

        return [$share, $models];
    }

    private function threeFiles(array $attributes = []): array
    {
        return $this->makeShare([
            ['', 'one.jpg', 'one.jpg', 'first-bytes'],
            ['', 'two.jpg', 'two.jpg', 'second-bytes'],
            ['', 'three.jpg', 'three.jpg', 'third-bytes'],
        ], $attributes);
    }

    private function postSelected(Share $share, array $ids, array $extra = [])
    {
        return $this->post("/api/shares/{$share->long_id}/download/selected", array_merge(['files' => $ids], $extra));
    }

    /** @return array<string, string> entry name => contents */
    private function zipEntries(string $body): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'selection');
        $this->cleanup[] = $tmp;
        file_put_contents($tmp, $body);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, 'response body is not a readable zip');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            $this->assertSame(\ZipArchive::CM_STORE, $zip->statIndex($i)['comp_method']);
        }
        $zip->close();

        return $entries;
    }

    public function test_two_files_stream_as_zip_and_count_once(): void
    {
        [$share, [$one, , $three]] = $this->threeFiles();

        $response = $this->postSelected($share, [$one->id, $three->id]);

        $response->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Wedding - Day-selection.zip', $response->headers->get('Content-Disposition'));

        $entries = $this->zipEntries($response->streamedContent());
        $this->assertSame(['one.jpg' => 'first-bytes', 'three.jpg' => 'third-bytes'], $entries);
        $this->assertSame(1, $share->fresh()->download_count);
        $this->assertSame(1, Download::where('share_id', $share->id)->count());
    }

    public function test_one_file_downloads_directly(): void
    {
        [$share, [, $two]] = $this->threeFiles();

        $response = $this->postSelected($share, [$two->id]);

        $response->assertOk();
        $this->assertStringContainsString('two.jpg', $response->headers->get('Content-Disposition'));
        $this->assertSame('second-bytes', $response->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_one_file_with_percent_and_plus_in_name_downloads_directly(): void
    {
        [$share, [, $odd]] = $this->makeShare([
            ['', 'other.jpg', 'other.jpg', 'other-bytes'],
            ['Day 1', 'odd.jpg', '50%20off+more #1.jpg', 'odd-bytes'],
        ]);

        $response = $this->postSelected($share, [$odd->id]);

        $response->assertOk();
        $this->assertSame('odd-bytes', $response->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_one_file_in_single_file_share_downloads_from_disk(): void
    {
        $owner = User::createAccount([
            'name' => 'Single Owner',
            'email' => 'single' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);
        $path = 'test/' . $owner->id . '/' . uniqid();
        $dir = storage_path('app/shares/' . $path);
        mkdir($dir, 0750, true);
        file_put_contents($dir . '/only.jpg', 'only-bytes');
        $this->cleanup[] = $dir . '/only.jpg';
        $this->cleanup[] = $dir;

        $share = Share::create([
            'user_id' => $owner->id, 'name' => 'Single', 'path' => $path,
            'long_id' => 'share-' . uniqid(), 'size' => 10, 'file_count' => 1,
            'download_count' => 0, 'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7), 'status' => 'ready',
        ]);
        $file = File::create([
            'name' => 'only.jpg', 'original_name' => 'only.jpg', 'size' => 10,
            'type' => 'image/jpeg', 'share_id' => $share->id, 'full_path' => '',
        ]);

        $response = $this->postSelected($share, [$file->id]);

        $response->assertOk();
        $this->assertStringContainsString('only.jpg', $response->headers->get('Content-Disposition'));
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_selected_zip_keeps_paths_with_odd_names(): void
    {
        [$share, $files] = $this->makeShare([
            ['Day 1', 'cafe_2_100_.jpg', 'café #2 100%.jpg', 'cafe-bytes'],
            ['Day 2', 'a_b.mov', 'a b.mov', 'mov-bytes'],
        ]);

        $response = $this->postSelected($share, [$files[0]->id, $files[1]->id]);

        $response->assertOk();
        $this->assertSame([
            'Day 1/café #2 100%.jpg' => 'cafe-bytes',
            'Day 2/a b.mov' => 'mov-bytes',
        ], $this->zipEntries($response->streamedContent()));
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_foreign_or_empty_ids_rejected(): void
    {
        [$share, [$one]] = $this->threeFiles();
        [, [$foreign]] = $this->threeFiles();

        $this->postSelected($share, [$one->id, $foreign->id])->assertStatus(422);
        $this->postSelected($share, [$foreign->id])->assertStatus(422);
        $this->postSelected($share, [])->assertStatus(422);
        $this->post("/api/shares/{$share->long_id}/download/selected")->assertStatus(422);
        $this->postSelected($share, ['abc'])->assertStatus(422);

        $this->assertSame(0, $share->fresh()->download_count);
        $this->assertSame(0, Download::where('share_id', $share->id)->count());
    }

    public function test_password_and_limit_enforced(): void
    {
        [$share, [$one, $two]] = $this->threeFiles(['password' => Hash::make('secret')]);

        $this->postSelected($share, [$one->id, $two->id])->assertStatus(401);
        $this->postSelected($share, [$one->id, $two->id], ['password' => 'wrong'])->assertStatus(401);
        $this->postSelected($share, [$one->id], ['password' => 'wrong'])->assertStatus(401);
        $this->assertSame(0, $share->fresh()->download_count);

        $this->postSelected($share, [$one->id, $two->id], ['password' => 'secret'])->assertOk();
        $this->assertSame(1, $share->fresh()->download_count);

        [$limited, [$a, $b]] = $this->threeFiles(['download_limit' => 1, 'download_count' => 1]);

        $this->postSelected($limited, [$a->id, $b->id])->assertStatus(410);
        $this->postSelected($limited, [$a->id])->assertStatus(410);
        $this->assertSame(1, $limited->fresh()->download_count);
    }

    public function test_expired_share_rejected(): void
    {
        [$share, [$one, $two]] = $this->threeFiles(['expires_at' => Carbon::now()->subDay()]);

        $this->postSelected($share, [$one->id, $two->id])->assertStatus(410);
        $this->assertSame(0, $share->fresh()->download_count);
    }

    public function test_selected_zip_entries_cannot_escape_the_archive(): void
    {
        [$share, $files] = $this->makeShare([
            ['', 'evil.txt', '../../evil.txt', 'evil-bytes'],
            ['Day 1', 'x.jpg', '..\\..\\x.jpg', 'x-bytes'],
            ['../../etc', 'y.jpg', '/etc/y.jpg', 'y-bytes'],
            ['', 'dots.jpg', '..', 'dots-bytes'],
        ]);

        $response = $this->postSelected($share, array_map(fn ($f) => $f->id, $files));

        $response->assertOk();
        $entries = $this->zipEntries($response->streamedContent());
        $this->assertCount(4, $entries);
        foreach (array_keys($entries) as $name) {
            $this->assertStringNotContainsString('..', $name);
            $this->assertStringNotContainsString('\\', $name);
            $this->assertStringStartsNotWith('/', $name);
        }
        $this->assertSame([
            'evil.txt' => 'evil-bytes',
            'Day 1/x.jpg' => 'x-bytes',
            'etc/y.jpg' => 'y-bytes',
            'dots.jpg' => 'dots-bytes',
        ], $entries);
    }

    public function test_duplicate_entry_names_are_numbered_not_dropped(): void
    {
        [$share, $files] = $this->makeShare([
            ['Day 1', 'img.jpg', 'IMG 1.jpg', 'first-bytes'],
            ['Day 1', 'img_1.jpg', 'IMG 1.jpg', 'second-bytes'],
            ['Day 1', 'img_2.jpg', 'IMG 1.jpg', 'third-bytes'],
        ]);

        $response = $this->postSelected($share, array_map(fn ($f) => $f->id, $files));

        $response->assertOk();
        $this->assertSame([
            'Day 1/IMG 1.jpg' => 'first-bytes',
            'Day 1/IMG 1 (2).jpg' => 'second-bytes',
            'Day 1/IMG 1 (3).jpg' => 'third-bytes',
        ], $this->zipEntries($response->streamedContent()));
    }
}
