<?php

namespace App\Services;

use App\Models\File;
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
            $entryName = $file->full_path ? $file->full_path . '/' . $file->display_name : $file->display_name;
            $entries[$entryName] = $index;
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

    private function asciiFallback(string $name): string
    {
        return preg_replace('/[^\x20-\x7e]|[%"\\\\\/]/', '_', $name);
    }
}
