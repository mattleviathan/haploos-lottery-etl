<?php

namespace App\Etl\Parsers;

use Illuminate\Support\Facades\DB;

trait WritesRows
{
    private const CHUNK = 500;

    /**
     * Insert or update rows by their unique key.
     *
     * When $asOf is given, a row already stored from a newer file is left
     * alone, so files can be (re)processed in any order without an old file
     * overwriting newer data.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $key
     * @return int Rows written.
     */
    private function upsert(string $table, array $rows, array $key, ?string $asOf = null): int
    {
        $written = 0;

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            if ($asOf !== null) {
                $newer = DB::table($table)
                    ->whereIn($key[0], array_column($chunk, $key[0]))
                    ->where('source_as_of', '>', $asOf)
                    ->get($key)
                    ->map(fn ($stored) => $this->keyOf((array) $stored, $key))
                    ->flip();

                $chunk = array_filter($chunk, fn ($row) => ! $newer->has($this->keyOf($row, $key)));
            }

            if (! $chunk) {
                continue;
            }

            $now = now();
            $chunk = array_map(fn ($row) => $row + ['created_at' => $now, 'updated_at' => $now], $chunk);
            $update = array_values(array_diff(array_keys(reset($chunk)), $key, ['created_at']));

            DB::table($table)->upsert(array_values($chunk), $key, $update);
            $written += count($chunk);
        }

        return $written;
    }

    /** @param list<string> $key */
    private function keyOf(array $row, array $key): string
    {
        return implode("\0", array_map(fn ($column) => (string) $row[$column], $key));
    }
}
