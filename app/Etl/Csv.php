<?php

namespace App\Etl;

use Generator;

final class Csv
{
    /**
     * Every non-blank record in the stream, keyed by its 1-based position.
     *
     * @param  resource  $stream
     * @return Generator<int, list<string>>
     */
    public static function records($stream, string $separator): Generator
    {
        $row = 0;

        while (($fields = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $row++;

            if ($fields === [null]) {
                continue;
            }

            yield $row => $fields;
        }
    }

    /**
     * Records keyed by the column names in the file's first row.
     *
     * Ericsson's report files end every line, header included, with the
     * separator. When the header does, every row must too, and that empty
     * last field is dropped.
     *
     * @param  resource  $stream
     * @param  list<string>  $required  Column names the header must contain.
     * @return Generator<int, array<string, string>>
     */
    public static function withHeader($stream, string $separator, array $required): Generator
    {
        $header = null;
        $trailingSeparator = false;

        foreach (self::records($stream, $separator) as $row => $fields) {
            if ($header === null) {
                if ($trailingSeparator = end($fields) === '') {
                    array_pop($fields);
                }

                // Ericsson's transaction files sometimes arrive with the
                // header wrapped onto a second line in the middle of a
                // quoted column name ("Amoun\nt"), so drop line breaks.
                $header = array_map(fn ($name) => trim(str_replace(["\r", "\n"], '', $name)), $fields);

                if ($missing = array_diff($required, $header)) {
                    throw new InvalidFileException('Header is missing column(s): '.implode(', ', $missing));
                }

                continue;
            }

            if ($trailingSeparator && end($fields) === '') {
                array_pop($fields);
            } elseif ($trailingSeparator) {
                throw new InvalidFileException("Row {$row} does not end with the separator; it may be cut short.");
            }

            if (count($fields) !== count($header)) {
                throw new InvalidFileException(sprintf(
                    'Row %d has %d fields; the header has %d.', $row, count($fields), count($header),
                ));
            }

            yield $row => array_combine($header, $fields);
        }

        if ($header === null) {
            throw new InvalidFileException('File is empty; expected a header row.');
        }
    }
}
