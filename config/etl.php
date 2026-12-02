<?php

use App\Etl\Parsers\AccountHolderParser;
use App\Etl\Parsers\SettlementParser;
use App\Etl\Parsers\TransactionParser;
use App\Etl\Parsers\UserAccountBalanceParser;

return [

    /*
    | Where Ericsson's uploads land. The app runs on the SFTP host, so this is
    | a local directory (the `inbound` disk), read-only to the app user.
    */
    'inbound_disk' => 'inbound',

    // Ignore files modified more recently than this, so a file that is still
    // being uploaded is never ingested half-written.
    'stable_seconds' => (int) env('ETL_STABLE_SECONDS', 120),

    // Our own immutable copy of every inbound file, exactly as received
    // (still encrypted). Processing always reads from here.
    'archive_disk' => 'archive',

    'encrypted_extensions' => ['gpg', 'pgp', 'asc'],

    'gpg' => [
        'binary' => env('ETL_GPG_BINARY', 'gpg'),
        // Dedicated keyring holding the private key Ericsson encrypts to.
        'home' => env('ETL_GPG_HOME'),
        'passphrase' => env('ETL_GPG_PASSPHRASE'),
    ],

    /*
    | Filename pattern (fnmatch, matched against the name with any encryption
    | extension removed) => class implementing App\Etl\FileParser.
    | Files matching no pattern are recorded as "unrecognized" and left alone.
    */
    'parsers' => [
        'accountholderdata-*.csv' => AccountHolderParser::class,
        'transaction_*.csv' => TransactionParser::class,
        'settlement-*.csv' => SettlementParser::class,
        // The digit keeps this from also matching user-account-balances-extended-*.
        'user-account-balances-[0-9]*.csv' => UserAccountBalanceParser::class,
    ],

];
