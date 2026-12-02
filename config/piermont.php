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
    | ASSUMED: how Ericsson transfer types map to Alloy's [process_method,
    | category]. `in` applies when money enters the cardholder's account,
    | `out` when it leaves; `reversal` sets is_reversal ("the transaction is
    | a refund"). Types not listed use `default`. Valid combinations are in
    | the appendix of Alloy's mapping workbook, which allows an empty
    | process_method; that is used for adjustments, which fit none of them.
    |
    | The keys are every transfer type seen in Ericsson's files so far.
    */
    'transfer_types' => [
        'default' => ['in' => ['P2P', 'Deposit'], 'out' => ['P2P', 'Withdrawal']],

        'CARD_DEBIT' => ['in' => ['Card', 'Purchase Return'], 'out' => ['Card', 'Purchase']],
        'CARD_DEBIT_REVERSAL' => ['in' => ['Card', 'Purchase Return'], 'out' => ['Card', 'Purchase'], 'reversal' => true],
        'CARD_REFUND' => ['in' => ['Card', 'Purchase Return'], 'out' => ['Card', 'Purchase'], 'reversal' => true],
        'CARD_REFUND_REVERSAL' => ['in' => ['Card', 'Purchase Return'], 'out' => ['Card', 'Purchase'], 'reversal' => true],

        // Prize money loaded to the wallet. No Alloy method describes a
        // book transfer from our funding account, so P2P is the nearest.
        'CUSTOM_PAYOUT' => ['in' => ['P2P', 'Deposit'], 'out' => ['P2P', 'Withdrawal']],

        'ACCOUNT_INACTIVITY_FEE' => ['in' => [null, 'Adjustment'], 'out' => ['Internal', 'Service Charge']],
        'REVERSAL_FEE' => ['in' => [null, 'Adjustment'], 'out' => ['Internal', 'Service Charge']],

        'ADJUSTMENT' => ['in' => [null, 'Adjustment'], 'out' => [null, 'Adjustment']],
        'ADJUSTMENT_COMMISSIONING' => ['in' => [null, 'Adjustment'], 'out' => [null, 'Adjustment']],
    ],

    // Fees are sent as their own transactions.
    'fee' => ['process_method' => 'Internal', 'category' => 'Service Charge'],

    // Ericsson transaction status => Alloy status. Anything else is sent
    // with a blank status and the raw value in status_detail.
    // COMPLETED, FAILED and ONGOING are what the files contain; the other
    // three are the ones Ericsson's document lists.
    'transaction_statuses' => [
        'COMPLETED' => 'Completed',
        'FAILED' => 'Rejected',
        'ONGOING' => 'Pending',
        'COMMITTED' => 'Completed',
        'ROLLEDBACK' => 'Cancelled',
        'TIMEDOUT' => 'Declined',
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
