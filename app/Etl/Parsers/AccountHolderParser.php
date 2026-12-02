<?php

namespace App\Etl\Parsers;

use App\Etl\Csv;
use App\Etl\Field;
use App\Etl\FileParser;
use App\Etl\InvalidFileException;
use App\Etl\ParseResult;
use App\Models\InboundFile;
use Illuminate\Support\Carbon;

/**
 * accountholderdata-<ISO timestamp>.v2.csv.pgp
 *
 * Ericsson's "Basic Account Holder Data Report", version 2.0: comma-separated,
 * quoted, 22 columns, no header row. Each daily file lists every account
 * holder. Column 5 (identificationnumber, a government ID number) is
 * deliberately not loaded.
 */
class AccountHolderParser implements FileParser
{
    use WritesRows;

    private const COLUMNS = 22;

    public function parse($stream, InboundFile $file): ParseResult
    {
        $asOf = $this->asOf($file);
        $rows = [];

        foreach (Csv::records($stream, ',') as $n => $f) {
            if (count($f) !== self::COLUMNS) {
                throw new InvalidFileException(sprintf('Row %d has %d fields; expected %d.', $n, count($f), self::COLUMNS));
            }

            $rows[] = [
                'first_name' => Field::text($f[0], 255, $n, 'column 1'),
                'last_name' => Field::text($f[1], 255, $n, 'column 2'),
                'identity' => Field::required($f[2], 100, $n, 'column 3'),
                'identity_type' => Field::required($f[3], 20, $n, 'column 4'),
                'id_document_type' => Field::text($f[5], 20, $n, 'column 6'),
                'id_document_issued_on' => $this->date($f[6], $n, 'column 7'),
                'id_document_expires_on' => $this->date($f[7], $n, 'column 8'),
                'date_of_birth' => $this->date($f[8], $n, 'column 9'),
                'country_of_birth' => Field::text($f[9], 100, $n, 'column 10'),
                'gender' => Field::text($f[10], 20, $n, 'column 11'),
                'address_line1' => Field::text($f[11], 255, $n, 'column 12'),
                'address_line2' => Field::text($f[12], 255, $n, 'column 13'),
                'address_line3' => Field::text($f[13], 255, $n, 'column 14'),
                'address_line4' => Field::text($f[14], 255, $n, 'column 15'),
                'address_line5' => Field::text($f[15], 255, $n, 'column 16'),
                'city' => Field::text($f[16], 100, $n, 'column 17'),
                'profession' => Field::text($f[17], 255, $n, 'column 18'),
                'status' => Field::required($f[18], 30, $n, 'column 19'),
                'profile' => Field::required($f[19], 100, $n, 'column 20'),
                'nationality' => Field::text($f[20], 100, $n, 'column 21'),
                'country_of_residence' => Field::text($f[21], 100, $n, 'column 22'),
                'source_as_of' => $asOf,
                'inbound_file_id' => $file->id,
            ];
        }

        $loaded = $this->upsert('account_holders', $rows, ['identity_type', 'identity'], $asOf);

        return new ParseResult(count($rows), $loaded);
    }

    /**
     * Ericsson's examples show dates as full timestamps with an offset
     * (2012-01-01T00:00:00.000+01:00); the files received so far carry the
     * date alone. Either way only the calendar date as written is kept.
     */
    private function date(?string $value, int $row, string $column): ?string
    {
        $value = trim((string) $value);

        return Field::dateTime(preg_replace('/^(\d{4}-\d\d-\d\d)T\S+$/', '$1', $value), 'Y-m-d', $row, $column);
    }

    /** The snapshot time in the filename, converted to UTC. */
    private function asOf(InboundFile $file): string
    {
        if (! preg_match('/accountholderdata-(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?[+-]\d\d:\d\d)\./', $file->filename, $m)) {
            throw new InvalidFileException('Filename does not contain a snapshot timestamp.');
        }

        return Carbon::parse($m[1])->utc()->format('Y-m-d H:i:s');
    }
}
