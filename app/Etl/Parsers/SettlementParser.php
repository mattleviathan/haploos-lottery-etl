<?php

namespace App\Etl\Parsers;

use App\Etl\Csv;
use App\Etl\Field;
use App\Etl\FileParser;
use App\Etl\InvalidFileException;
use App\Etl\ParseResult;
use App\Models\InboundFile;

/**
 * settlement-<date>.csv
 *
 * Ericsson's end-of-day "Settlement Report": successful bank settlements,
 * including manually completed ones. Semicolon-separated, unquoted, with a
 * header row and a trailing separator on every line. Upserted on
 * bankTransactionId, which Ericsson prefixes with "M-" when the transfer was
 * finished manually.
 */
class SettlementParser implements FileParser
{
    use WritesRows;

    private const REQUIRED = [
        'startDateTime', 'endDateTime', 'bankTransactionId', 'financialTransactionId', 'transferType',
        'bankCode', 'bankAccountNumber', 'receiverFirstName', 'receiverSurname', 'receiverMSISDN',
        'amount', 'currency', 'transactionStartDateTime', 'commitDateTime', 'manuallyFinished',
        'manualCommitUserId',
    ];

    public function parse($stream, InboundFile $file): ParseResult
    {
        $rows = [];

        foreach (Csv::withHeader($stream, ';', self::REQUIRED) as $n => $r) {
            $text = fn (string $column, int $max) => Field::text($r[$column], $max, $n, $column);
            $time = fn (string $column) => Field::dateTime($r[$column], Field::REPORT_DATETIME, $n, $column);
            $present = fn (string $column, mixed $value) => $value
                ?? throw new InvalidFileException("Row {$n}: {$column} is empty.");

            $rows[] = [
                'bank_transaction_id' => $present('bankTransactionId', $text('bankTransactionId', 64)),
                'financial_transaction_id' => $text('financialTransactionId', 40),
                'window_start' => $present('startDateTime', $time('startDateTime')),
                'window_end' => $present('endDateTime', $time('endDateTime')),
                'transfer_type' => $text('transferType', 50),
                'bank_code' => $text('bankCode', 40),
                'bank_account_number' => $text('bankAccountNumber', 64),
                'receiver_first_name' => $text('receiverFirstName', 255),
                'receiver_surname' => $text('receiverSurname', 255),
                'receiver_msisdn' => $text('receiverMSISDN', 30),
                'amount' => $present('amount', Field::decimal($r['amount'], $n, 'amount')),
                'currency' => $present('currency', $text('currency', 10)),
                'transaction_started_at' => $time('transactionStartDateTime'),
                'committed_at' => $time('commitDateTime'),
                'manually_finished' => Field::boolean($r['manuallyFinished'], $n, 'manuallyFinished'),
                'manual_commit_user_id' => $text('manualCommitUserId', 100),
                'inbound_file_id' => $file->id,
            ];
        }

        return new ParseResult(count($rows), $this->upsert('settlements', $rows, ['bank_transaction_id']));
    }
}
