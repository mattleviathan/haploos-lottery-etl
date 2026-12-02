<?php

namespace App\Etl\Parsers;

use App\Etl\Csv;
use App\Etl\Field;
use App\Etl\FileParser;
use App\Etl\InvalidFileException;
use App\Etl\ParseResult;
use App\Models\InboundFile;

/**
 * user-account-balances-<date>.csv
 *
 * Ericsson's end-of-day "User Account Balances" report. Semicolon-separated,
 * unquoted, with a header row and a trailing separator on every line. Each
 * daily file lists every wallet; all of them are kept, one row per account
 * per report date.
 */
class UserAccountBalanceParser implements FileParser
{
    use WritesRows;

    private const REQUIRED = [
        'reportDate', 'accountId', 'accountHolderId', 'msisdn', 'profile', 'accountType',
        'accountStatus', 'balance', 'currency', 'bankDomain', 'lastActivityTime',
    ];

    public function parse($stream, InboundFile $file): ParseResult
    {
        $rows = [];

        foreach (Csv::withHeader($stream, ';', self::REQUIRED) as $n => $r) {
            $text = fn (string $column, int $max) => Field::text($r[$column], $max, $n, $column);
            $present = fn (string $column, mixed $value) => $value
                ?? throw new InvalidFileException("Row {$n}: {$column} is empty.");

            $rows[] = [
                'reported_at' => $present('reportDate', Field::dateTime($r['reportDate'], Field::REPORT_DATETIME, $n, 'reportDate')),
                'account_id' => $present('accountId', $text('accountId', 40)),
                'account_holder_id' => $text('accountHolderId', 40),
                'msisdn' => $text('msisdn', 30),
                'profile' => $text('profile', 100),
                'account_type' => $text('accountType', 100),
                'account_status' => $text('accountStatus', 30),
                'balance' => $present('balance', Field::decimal($r['balance'], $n, 'balance')),
                'currency' => $present('currency', $text('currency', 10)),
                'bank_domain' => $text('bankDomain', 20),
                'last_activity_at' => Field::dateTime($r['lastActivityTime'], Field::REPORT_DATETIME, $n, 'lastActivityTime'),
                'inbound_file_id' => $file->id,
            ];
        }

        return new ParseResult(count($rows), $this->upsert('account_balances', $rows, ['reported_at', 'account_id']));
    }
}
