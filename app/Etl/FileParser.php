<?php

namespace App\Etl;

use App\Models\InboundFile;

interface FileParser
{
    /**
     * Load one file into the database.
     *
     * Runs inside a database transaction that is rolled back if this throws
     * or if decryption fails part-way, so partial loads never persist. Read
     * the stream line by line; do not buffer the whole file.
     *
     * Exception messages are stored in the ledger and logged, so they must
     * never contain row contents (cardholder data). Use line numbers.
     *
     * @param  resource  $stream  Plaintext contents of the file.
     */
    public function parse($stream, InboundFile $file): ParseResult;
}
