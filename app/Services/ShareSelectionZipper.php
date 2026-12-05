<?php

namespace App\Services;

use App\Models\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Streams a chosen set of files out of a multi-file share's zip as a new,
 * uncompressed zip. Media is already compressed, so STORE keeps it fast.
 */
class ShareSelectionZipper
{
    /**
     * Index in the share zip of each file, keyed by the entry name it gets in
     * the selection zip ({full_path}/{display_name}). Null if any file is
     * missing from the share zip, so nothing is counted for a broken request.
     *
     * @param iterable<File> $files
     * @return array<string, int>|null
     */
    public function locate(string $zipPath, iterable $files): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }

        $entries = [];
        foreach ($files as $file) {
            $stored = $file->full_path ? $file->full_path . '/' . $file->name : $file->name;
            $index = $zip->locateName($stored);
            if ($index === false) {
                $index = $zip->locateName($file->name);
            }
            if ($index === false) {
                $zip->close();
                return null;
            }
            $entries[$this->uniqueName($this->entryName($file), $entries)] = $index;
        }

        $zip->close();

        return $entries;
    }

    /**
     * @param array<string, int> $entries from locate()
     */
    public function response(string $zipPath, array $entries, string $downloadName): StreamedResponse
    {
        return new StreamedResponse(function () use ($zipPath, $entries) {
            $source = new \ZipArchive();
            if ($source->open($zipPath) !== true) {
                Log::warning('Selection download: could not open share zip after counting', ['zip' => $zipPath]);
                return;
            }

            $out = new ZipStream(
                defaultCompressionMethod: CompressionMethod::STORE,
                sendHttpHeaders: false,
                flushOutput: true,
            );

            foreach ($entries as $entryName => $index) {
                $stream = $source->getStream($source->getNameIndex($index));
                if (!$stream) {
                    Log::warning('Selection download: skipped an entry that could not be read', ['zip' => $zipPath, 'entry' => $entryName]);
                    continue;
                }
                $out->addFileFromStream($entryName, $stream);
                fclose($stream);
            }

            $out->finish();
            $source->close();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $downloadName,
                $this->asciiFallback($downloadName)
            ),
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * {full_path}/{display_name} made safe to extract: original_name comes
     * from the uploading client, so it may hold "..", a leading "/" or "\".
     * Folder segments that are empty, "." or ".." are dropped, and the name is
     * reduced to its last segment, falling back to the stored name.
     */
    private function entryName(File $file): string
    {
        $folder = $this->segments((string) $file->full_path);
        $base = $this->segments((string) $file->display_name);
        if (!$base) {
            $base = $this->segments((string) $file->name);
        }

        return implode('/', [...$folder, end($base) ?: 'file']);
    }

    /** @return string[] */
    private function segments(string $path): array
    {
        $path = preg_replace('/[\x00-\x1f\x7f]/', '', str_replace('\\', '/', $path));

        return array_values(array_filter(
            explode('/', $path),
            fn (string $segment) => !in_array(trim($segment), ['', '.', '..'], true)
        ));
    }

    /**
     * "name.ext", or "name (2).ext", "name (3).ext"... if that is taken, so
     * two selected files with the same name both end up in the zip.
     *
     * @param array<string, int> $taken
     */
    private function uniqueName(string $entryName, array $taken): string
    {
        if (!isset($taken[$entryName])) {
            return $entryName;
        }

        $dot = strrpos($entryName, '.');
        $slash = strrpos($entryName, '/');
        $hasExt = $dot !== false && $dot > ($slash === false ? 0 : $slash + 1);
        $stem = $hasExt ? substr($entryName, 0, $dot) : $entryName;
        $ext = $hasExt ? substr($entryName, $dot) : '';

        for ($n = 2; isset($taken["{$stem} ({$n}){$ext}"]); $n++);

        return "{$stem} ({$n}){$ext}";
    }

    private function asciiFallback(string $name): string
    {
        return preg_replace('/[^\x20-\x7e]|[%"\\\\\/]/', '_', $name);
    }
}
