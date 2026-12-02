<?php

/*
 * The daily event files for Alloy, Piermont Bank's transaction-monitoring
 * vendor. Several values here are placeholders agreed with nobody yet; each
 * is marked ASSUMED and should be replaced once Piermont/Alloy answer.
 */
return [

    // Where the files are delivered, and where our own copies are kept.
    'disk' => 'piermont',
    'archive_disk' => 'archive',

    // File name prefixes; the name is <prefix>_<YYYY-MM-DD>.csv. These must
    // match the manifest registered with Alloy, and are sent in this order.
    'prefixes' => [
        'persons' => 'persons',
        'accounts' => 'accounts',
        'transactions' => 'transactions',
    ],

    // ASSUMED: Ericsson has not said what timezone its datetimes are in.
    'ericsson_timezone' => env('ETL_ERICSSON_TIMEZONE', 'UTC'),

    // Account holders with these profiles (fnmatch patterns) are the
    // cardholders. Everyone else is one of our own service accounts.
    'person_profiles' => ['Haploos*UserProfile'],

    // ASSUMED: Alloy marks NAICS Code required even for persons. 713290 is
    // "Other Gambling Industries", which covers lotteries.
    'naics_code' => env('PIERMONT_NAICS_CODE', '713290'),

    // ASSUMED: every transaction's counterparty is reported as Haploos.
    'counterparty' => [
        'external_counterparty_id' => 'HAPLOOS',
        'account_name' => 'Haploos',
        'type' => 'business',
        'country_code' => 'US',
    ],

    'account' => [
        'account_class' => 'deposit',
        'country_code' => 'US',
        'account_holder_type' => 'primary',
    ],

    /*
    | ASSUMED: how Ericsson transfer types map to Alloy's process_method and
    | category. `in` is the category when money enters the cardholder's
    | account, `out` when it leaves. Types not listed use `default`. Valid
    | combinations are in the appendix of Alloy's mapping workbook.
    */
    'transfer_types' => [
        'default' => ['process_method' => 'P2P', 'in' => 'Deposit', 'out' => 'Withdrawal'],
    ],

    // Fees are sent as their own transactions.
    'fee' => ['process_method' => 'Internal', 'category' => 'Service Charge'],

    // Ericsson transaction status => Alloy status. Anything else is sent
    // with a blank status and the raw value in status_detail.
    'transaction_statuses' => [
        'COMMITTED' => 'Completed',
        'ROLLEDBACK' => 'Cancelled',
        'TIMEDOUT' => 'Declined',
        'PENDING' => 'Pending',
        'FAILED' => 'Rejected',
    ],

    // Ericsson account status => Alloy's preferred values.
    'account_statuses' => [
        'ACTIVE' => 'Active',
        'CLOSED' => 'Closed',
        'DORMANT' => 'Inactive',
        'INACTIVE' => 'Inactive',
        'PASSIVE' => 'Inactive',
        'BLOCKED' => 'Restricted',
        'FROZEN' => 'Restricted',
        'SUSPENDED' => 'Restricted',
    ],

];
