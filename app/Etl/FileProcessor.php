<?php

namespace App\Etl;

use App\Enums\InboundFileStatus;
use App\Models\InboundFile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class FileProcessor
{
    public function __construct(private Gpg $gpg) {}

    /**
     * The parser class configured for this file, or null if none matches.
     *
     * @return class-string<FileParser>|null
     */
    public function parserFor(InboundFile $file): ?string
    {
        $name = basename($file->filename);

        if ($file->encrypted) {
            $name = pathinfo($name, PATHINFO_FILENAME);
        }

        foreach (config('etl.parsers') as $pattern => $parser) {
            if (fnmatch($pattern, $name, FNM_CASEFOLD)) {
                return $parser;
            }
        }

        return null;
    }

    /**
     * Load one file. Everything the parser writes is committed only if the
     * whole file was read and (for encrypted files) decrypted successfully.
     *
     * @param  class-string<FileParser>  $parserClass
     */
    public function process(InboundFile $file, string $parserClass): ParseResult
    {
        $parser = app($parserClass);
        $path = Storage::disk(config('etl.archive_disk'))->path($file->archived_path);

        try {
            $result = DB::transaction(function () use ($file, $parser, $path) {
                if ($file->encrypted) {
                    return $this->gpg->decrypt($path, fn ($stream) => $parser->parse($stream, $file));
                }

                $stream = fopen($path, 'r');

                try {
                    return $parser->parse($stream, $file);
                } finally {
                    fclose($stream);
                }
            });
        } catch (QueryException $e) {
            // The driver's message and the bound values can contain row
            // contents, so neither may reach the ledger or the log.
            throw new RuntimeException(sprintf(
                'Database error while loading (SQLSTATE %s, driver code %s).',
                $e->errorInfo[0] ?? $e->getCode(),
                $e->errorInfo[1] ?? 'unknown',
            ));
        }

        $file->update([
            'status' => InboundFileStatus::Processed,
            'parser' => $parserClass,
            'rows_total' => $result->rowsTotal,
            'rows_loaded' => $result->rowsLoaded,
            'error' => null,
            'processed_at' => now(),
        ]);

        return $result;
    }
}
