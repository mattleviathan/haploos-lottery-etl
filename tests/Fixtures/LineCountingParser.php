<?php

namespace Tests\Fixtures;

use App\Etl\FileParser;
use App\Etl\ParseResult;
use App\Models\InboundFile;
use App\Models\OutboundFile;
use RuntimeException;

/**
 * Writes one database row per file (so tests can see whether the surrounding
 * transaction committed) and fails on any line reading "BOOM".
 */
class LineCountingParser implements FileParser
{
    /** @var list<string> */
    public static array $lines = [];

    public function parse($stream, InboundFile $file): ParseResult
    {
        OutboundFile::create([
            'filename' => 'marker-'.$file->id,
            'business_date' => '2026-01-01',
            'sha256' => str_repeat('0', 64),
            'size_bytes' => 0,
            'rows_total' => 0,
            'archived_path' => 'n/a',
        ]);

        $count = 0;

        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");

            if ($line === 'BOOM') {
                throw new RuntimeException('Bad line '.($count + 1));
            }

            self::$lines[] = $line;
            $count++;
        }

        return new ParseResult($count, $count);
    }
}
