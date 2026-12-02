<?php

namespace App\Etl\Parsers;

use App\Etl\Csv;
use App\Etl\Field;
use App\Etl\FileParser;
use App\Etl\InvalidFileException;
use App\Etl\ParseResult;
use App\Models\InboundFile;

/**
 * transaction_<from>_<to>.csv
 *
 * Ericsson's "Basic Financial Transaction Report": semicolon-separated,
 * quoted, with a header row. The report has eight versions with different
 * column sets, and we have received more than one, so columns are matched by
 * name; columns a file lacks are stored as null and unknown ones are ignored.
 *
 * Ericsson appends to these files through the day and windows overlap, so
 * rows are upserted on TransactionID. FinancialTransactionID is not unique:
 * a PARTIAL_REVERSAL and its DEBT_COLLECTION entries share one.
 *
 * Not loaded: From/ToIdentificationNumber and LocationData1-7, which
 * Ericsson sends encrypted, and only when a certificate has been set up.
 */
class TransactionParser implements FileParser
{
    use WritesRows;

    private const DATETIME = 'Y-m-d H:i:s';

    private const REQUIRED = ['TransactionID', 'DateTime', 'TransferType', 'Amount', 'Currency', 'TransactionStatus'];

    public function parse($stream, InboundFile $file): ParseResult
    {
        $asOf = $this->asOf($file);
        $rows = [];

        foreach (Csv::withHeader($stream, ';', self::REQUIRED) as $n => $r) {
            $text = fn (string $column, int $max) => Field::text($r[$column] ?? null, $max, $n, $column);
            $decimal = fn (string $column) => Field::decimal($r[$column] ?? null, $n, $column);

            $row = [
                'transaction_id' => Field::required($r['TransactionID'], 40, $n, 'TransactionID'),
                'financial_transaction_id' => $text('FinancialTransactionID', 40),
                'external_transaction_id' => $text('ExternalTransactionID', 100),
                'version' => $text('Version', 10),
                'transacted_at' => Field::dateTime($r['DateTime'], self::DATETIME, $n, 'DateTime')
                    ?? throw new InvalidFileException("Row {$n}: DateTime is empty."),
                'initiating_user' => $text('InitiatingUser', 100),
                'real_user' => $text('RealUser', 100),
            ];

            foreach (['From' => 'from', 'To' => 'to'] as $side => $prefix) {
                $row += [
                    "{$prefix}_id" => $text("{$side}ID", 40),
                    "{$prefix}_msisdn" => $text("{$side}MSISDN", 30),
                    "{$prefix}_username" => $text("{$side}Username", 100),
                    "{$prefix}_identification_type" => $text("{$side}IdentificationType", 20),
                    "{$prefix}_profile" => $text("{$side}Profile", 100),
                    "{$prefix}_account" => $text("{$side}Account", 100),
                    "{$prefix}_fee" => $decimal("{$side}Fee"),
                    "{$prefix}_loyalty_reward" => $decimal("{$side}LoyaltyReward"),
                    "{$prefix}_loyalty_fee" => $decimal("{$side}LoyaltyFee"),
                    "{$prefix}_bank_domain" => $text("{$side}BankDomain", 20),
                ];
            }

            $rows[] = $row + [
                'transfer_type' => Field::required($r['TransferType'], 50, $n, 'TransferType'),
                'amount' => $decimal('Amount') ?? throw new InvalidFileException("Row {$n}: Amount is empty."),
                'currency' => Field::required($r['Currency'], 10, $n, 'Currency'),
                'status' => Field::required($r['TransactionStatus'], 30, $n, 'TransactionStatus'),
                'context' => $text('Context', 255),
                'provider_category' => $text('ProviderCategory', 100),
                'transaction_text' => $text('TransactionText', 5000),
                'comment' => $text('Comment', 5000),
                'source_as_of' => $asOf,
                'inbound_file_id' => $file->id,
            ];
        }

        $loaded = $this->upsert('wallet_transactions', $rows, ['transaction_id'], $asOf);

        return new ParseResult(count($rows), $loaded);
    }

    /** The end of the reporting window in the filename, as sent. */
    private function asOf(InboundFile $file): string
    {
        if (! preg_match('/transaction_\d{8}_\d{6}_(\d{8}_\d{6})\./', $file->filename, $m)) {
            throw new InvalidFileException('Filename does not contain a reporting window.');
        }

        return Field::dateTime($m[1], Field::REPORT_DATETIME, 0, 'filename window')
            ?? throw new InvalidFileException('Filename does not contain a reporting window.');
    }
}
