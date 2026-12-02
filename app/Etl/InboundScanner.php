<?php

namespace App\Etl;

use App\Enums\InboundFileStatus;
use App\Models\InboundFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class InboundScanner
{
    /**
     * Register every new, fully uploaded file in the ledger and copy it to
     * the archive. Safe to run repeatedly.
     *
     * @return list<InboundFile> The files registered by this run.
     */
    public function scan(): array
    {
        $inbound = Storage::disk(config('etl.inbound_disk'));
        $archive = Storage::disk(config('etl.archive_disk'));
        $cutoff = now()->subSeconds(config('etl.stable_seconds'))->getTimestamp();
        $registered = [];

        $paths = $inbound->allFiles();
        sort($paths);

        foreach ($paths as $path) {
            if ($this->isTemporary($path)) {
                continue;
            }

            $modified = $inbound->lastModified($path);
            $size = $inbound->size($path);

            if ($modified > $cutoff) {
                continue; // Possibly still uploading; pick it up next run.
            }

            // Cheap check first so unchanged files are not re-hashed every run.
            $known = InboundFile::where('filename', $path)
                ->where('size_bytes', $size)
                ->where('file_modified_at', Carbon::createFromTimestamp($modified))
                ->exists();

            if ($known) {
                continue;
            }

            $sha256 = $this->hash($inbound, $path);

            if ($existing = InboundFile::where('filename', $path)->where('sha256', $sha256)->first()) {
                $existing->update(['file_modified_at' => Carbon::createFromTimestamp($modified)]);

                continue;
            }

            $archivedPath = sprintf('inbound/%s/%s_%s', now()->format('Y/m'), substr($sha256, 0, 12), basename($path));
            $archive->writeStream($archivedPath, $inbound->readStream($path));

            $registered[] = InboundFile::create([
                'filename' => $path,
                'sha256' => $sha256,
                'size_bytes' => $size,
                'encrypted' => $this->isEncrypted($path),
                'status' => InboundFileStatus::Discovered,
                'archived_path' => $archivedPath,
                'file_modified_at' => Carbon::createFromTimestamp($modified),
            ]);
        }

        return $registered;
    }

    private function hash(Filesystem $disk, string $path): string
    {
        $context = hash_init('sha256');
        $stream = $disk->readStream($path);
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    private function isEncrypted(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), config('etl.encrypted_extensions'), true);
    }

    private function isTemporary(string $path): bool
    {
        return Str::startsWith(basename($path), '.')
            || Str::endsWith(strtolower($path), ['.tmp', '.part', '.filepart']);
    }
}
