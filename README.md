# Lottery ETL

Console-only Laravel app that runs on the SFTP host. It loads the data files
Ericsson uploads into a database the lottery web app can read, and will
produce the daily file for Piermont Bank. There is no web server.

## How ingest works

`php artisan etl:ingest` (scheduled every 15 minutes) does two things:

1. `etl:scan` finds new files in the inbound directory, skipping anything
   modified in the last `ETL_STABLE_SECONDS` (it may still be uploading).
   Each new file is hashed, copied as-is to the archive, and recorded in
   `inbound_files`.
2. `etl:process` loads pending files oldest first. Encrypted files
   (`.gpg`, `.pgp`, `.asc`) are decrypted by piping `gpg` straight into the
   parser, so plaintext never touches disk. Each file loads in one database
   transaction. If a file fails, nothing from it is kept, the run carries
   on with the remaining files, and the failed file is retried on the next
   run. Parsers must therefore not depend on files loading in order.

`php artisan etl:process --file=ID` re-runs one file regardless of status.

## What gets loaded

Layouts follow Ericsson's "System Reports, Ericsson Wallet Platform"
interwork description (25/155 19-CSH 109 698/4 Uen PAA4). We only have an
excerpt, marked preliminary, so the files actually received are the final
authority; where they differ from the document the parsers follow the files.

| File | Table | How it is loaded |
|---|---|---|
| `accountholderdata-*.csv.pgp` | `account_holders` | Daily full snapshot, no header row. Upserted on identity type + identity. |
| `transaction_<from>_<to>.csv` | `wallet_transactions` | One row per transaction, matched by header name. Upserted on `TransactionID` because windows overlap. |
| `settlement-*.csv` | `settlements` | One row per bank transfer. Upserted on `bankTransactionId`. |
| `user-account-balances-*.csv` | `account_balances` | Daily full snapshot, kept as history: one row per account per report date. |

Everything else (`*.sha`, the dormant/inactive/passive account lists, system
balances and the daily aggregate reports) has no parser and is recorded as
`unrecognized`.

- Government ID numbers (account holder `identificationnumber`,
  `From`/`ToIdentificationNumber`) are deliberately not loaded.
- Datetimes are stored as sent. Ericsson's document does not state a timezone.
- The `*.sha` files are Ericsson's signatures of the report files. They are
  not verified.
- Rows from a newer file are never overwritten by an older one, so any file
  can be re-run safely.

## Piermont export

`php artisan piermont:export` builds three CSV files for Alloy, Piermont
Bank's transaction-monitoring vendor, and uploads them to the `piermont` SFTP
disk in the order Alloy must load them:

| File | Built from |
|---|---|
| `persons_<date>.csv` | `account_holders` with a cardholder profile, plus state, postal code, email and phone from the lottery database |
| `accounts_<date>.csv` | each cardholder account's latest row in `account_balances` |
| `transactions_<date>.csv` | `wallet_transactions`, one record per cardholder side, with fees as separate records |

Each run sends only records that are new or changed since they were last
delivered (`outbound_records` remembers what was sent). A file already
delivered for a date is never replaced. `--dry-run` reports counts only;
`--no-upload` writes the files to the archive for inspection without sending.

The lottery database is read through the `lottery` connection
(`LOTTERY_DB_*`); give it a user with `SELECT` on `users` only.

Several values are placeholders until Piermont, Alloy and Ericsson answer;
they are marked ASSUMED in `config/piermont.php`: the timezone of Ericsson's
datetimes (`ETL_ERICSSON_TIMEZONE`, UTC), the NAICS code, the counterparty,
and the mapping from Ericsson transfer types to Alloy's categories. The
export is not scheduled yet.

## Adding a file type

Write a class implementing `App\Etl\FileParser` and map a filename pattern to
it in `config/etl.php` under `parsers`. Files matching no pattern are recorded
as `unrecognized` and do not block anything.

## Local development

PHP runs on the host; only MySQL is in Docker (port 3320).

```bash
docker compose up -d
php artisan migrate
php artisan test      # needs gpg installed
```

## Server setup

- Run the app as its own unix user, not the account Ericsson logs in with.
- `ETL_INBOUND_PATH`: Ericsson's upload directory, group-readable by the app user.
- `ETL_ARCHIVE_PATH`: a directory only the app user can read.
- `ETL_GPG_HOME`: a mode-700 keyring containing the private key
  (`gpg --homedir "$ETL_GPG_HOME" --import private.asc`).
- Cron for the app user: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
