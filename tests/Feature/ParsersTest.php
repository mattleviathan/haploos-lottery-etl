<?php

namespace Tests\Feature;

use App\Enums\InboundFileStatus;
use App\Models\InboundFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Loads made-up files in the layouts Ericsson sends through the real
 * parser configuration.
 */
class ParsersTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSACTION_HEADER = '"Version";"TransactionID";"FinancialTransactionID";"ExternalTransactionID";"DateTime";"InitiatingUser";"RealUser";"FromID";"FromMSISDN";"FromUsername";"FromIdentificationType";"FromIdentificationNumber";"FromProfile";"FromAccount";"FromFee";"FromLoyaltyReward";"FromLoyaltyFee";"FromBankDomain";"ToID";"ToMSISDN";"ToUsername";"ToIdentificationType";"ToIdentificationNumber";"ToProfile";"ToAccount";"ToFee";"ToLoyaltyReward";"ToLoyaltyFee";"ToBankDomain";"TransferType";"Amount";"Currency";"TransactionStatus";"Context";"ProviderCategory";"LocationData1";"LocationData2";"LocationData3";"LocationData4";"LocationData5";"LocationData6";"LocationData7";"Comment"';

    private const OLD_TRANSACTION_HEADER = '"Version";"TransactionID";"FinancialTransactionID";"ExternalTransactionID";"DateTime";"InitiatingUser";"RealUser";"FromID";"FromMSISDN";"FromProfile";"FromAccount";"FromFee";"FromBankDomain";"ToID";"ToMSISDN";"ToProfile";"ToAccount";"ToFee";"ToBankDomain";"TransferType";"Amount";"Currency";"TransactionStatus";"Context";"TransactionText";"Comment"';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/etl-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->root.'/inbound', recursive: true);
        File::makeDirectory($this->root.'/archive');

        config([
            'filesystems.disks.inbound.root' => $this->root.'/inbound',
            'filesystems.disks.archive.root' => $this->root.'/archive',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    private function upload(string $name, string $contents, int $ageSeconds = 600): void
    {
        $path = $this->root.'/inbound/'.$name;
        file_put_contents($path, $contents);
        touch($path, time() - $ageSeconds);
    }

    /** A transaction file line for the given header, with every unnamed column empty. */
    private function transactionLine(string $header, array $values): string
    {
        $columns = array_map(fn ($name) => trim($name, '"'), explode(';', $header));

        return implode(';', array_map(fn ($column) => '"'.($values[$column] ?? '').'"', $columns));
    }

    private function transactionFile(string $header, array ...$rows): string
    {
        $defaults = [
            'Version' => '1.0', 'DateTime' => '2026-11-06 14:03:22', 'FromID' => '700001', 'ToID' => '700002',
            'FromFee' => '0.00', 'TransferType' => 'TRANSFER', 'Amount' => '12.50', 'Currency' => 'USD',
            'TransactionStatus' => 'COMMITTED',
        ];

        return $header."\n".implode("\n", array_map(fn ($row) => $this->transactionLine($header, $row + $defaults), $rows))."\n";
    }

    public function test_transactions_are_loaded_by_column_name(): void
    {
        $this->upload('transaction_20261106_000000_20261107_000000.csv', $this->transactionFile(
            self::TRANSACTION_HEADER,
            ['TransactionID' => '5000001', 'FinancialTransactionID' => '900001', 'ToUsername' => 'funding', 'FromIdentificationNumber' => 'X1234567', 'Comment' => 'Has; a separator'],
            ['TransactionID' => '5000002', 'Amount' => '100.00', 'TransactionStatus' => 'ROLLEDBACK'],
        ));

        $this->artisan('etl:ingest')->assertSuccessful();

        $file = InboundFile::sole();
        $this->assertSame(2, $file->rows_total);
        $this->assertSame(2, $file->rows_loaded);

        $first = DB::table('wallet_transactions')->where('transaction_id', '5000001')->sole();
        $this->assertSame('900001', $first->financial_transaction_id);
        $this->assertSame('2026-11-06 14:03:22', $first->transacted_at);
        $this->assertSame('12.5000', $first->amount);
        $this->assertSame('funding', $first->to_username);
        $this->assertNull($first->from_msisdn);
        $this->assertSame('Has; a separator', $first->comment);
        $this->assertSame('2026-11-07 00:00:00', $first->source_as_of);
        $this->assertStringNotContainsString('X1234567', json_encode($first), 'ID numbers are not loaded.');
    }

    public function test_the_older_transaction_layout_loads_with_missing_columns_null(): void
    {
        $this->upload('transaction_20260806_000000_20260807_000000.csv', $this->transactionFile(
            self::OLD_TRANSACTION_HEADER,
            ['TransactionID' => '4000001', 'TransactionText' => 'Old layout'],
        ));

        $this->artisan('etl:ingest')->assertSuccessful();

        $row = DB::table('wallet_transactions')->sole();
        $this->assertSame('Old layout', $row->transaction_text);
        $this->assertNull($row->from_username);
        $this->assertNull($row->from_loyalty_fee);
    }

    public function test_a_header_wrapped_inside_a_column_name_is_still_read(): void
    {
        // As received from Ericsson: the header breaks inside "Amount" and
        // is followed by a blank line.
        $header = str_replace('"Amount"', "\"Amoun\nt\"", self::OLD_TRANSACTION_HEADER);
        $row = $this->transactionLine(self::OLD_TRANSACTION_HEADER, [
            'Version' => '4.0', 'TransactionID' => '6000001', 'DateTime' => '2026-11-26 20:15:00',
            'TransferType' => 'TRANSFER', 'Amount' => '42.00', 'Currency' => 'USD', 'TransactionStatus' => 'COMMITTED',
        ]);

        $this->upload('transaction_20261126_190000_20261127_190000.csv', "{$header}\n\n{$row}\n");

        $this->artisan('etl:ingest')->assertSuccessful();

        $transaction = DB::table('wallet_transactions')->sole();
        $this->assertSame('42.0000', $transaction->amount);
        $this->assertSame('USD', $transaction->currency);
        $this->assertSame('2026-11-27 19:00:00', $transaction->source_as_of);
        $this->assertSame(1, InboundFile::sole()->rows_total);
    }

    public function test_overlapping_windows_update_a_transaction_but_an_older_file_never_overwrites(): void
    {
        $this->upload('transaction_20261101_000000_20261102_000000.csv', $this->transactionFile(
            self::TRANSACTION_HEADER, ['TransactionID' => '5000001', 'TransactionStatus' => 'TIMEDOUT'],
        ), ageSeconds: 900);
        $this->upload('transaction_20261101_190000_20261102_190000.csv', $this->transactionFile(
            self::TRANSACTION_HEADER, ['TransactionID' => '5000001', 'TransactionStatus' => 'COMMITTED'],
        ), ageSeconds: 300);

        $this->artisan('etl:ingest')->assertSuccessful();

        $this->assertSame('COMMITTED', DB::table('wallet_transactions')->sole()->status);

        // Re-running the earlier file must not bring the old status back.
        $earlier = InboundFile::where('filename', 'like', '%20261102_000000.csv')->sole();
        $this->artisan('etl:process', ['--file' => $earlier->id])->assertSuccessful();

        $this->assertSame('COMMITTED', DB::table('wallet_transactions')->sole()->status);
        $this->assertSame(0, $earlier->refresh()->rows_loaded);
    }

    public function test_a_header_only_transaction_file_loads_nothing(): void
    {
        $this->upload('transaction_20260728_000000_20260729_000000.csv', self::TRANSACTION_HEADER."\n");

        $this->artisan('etl:ingest')->assertSuccessful();

        $this->assertSame(0, InboundFile::sole()->rows_total);
    }

    public function test_a_bad_row_fails_the_whole_file_without_recording_its_contents(): void
    {
        $this->upload('transaction_20261106_000000_20261107_000000.csv', $this->transactionFile(
            self::TRANSACTION_HEADER,
            ['TransactionID' => '5000001'],
            ['TransactionID' => '5000002', 'Amount' => 'SECRET-VALUE'],
        ));

        $this->artisan('etl:ingest')->assertFailed();

        $file = InboundFile::sole();
        $this->assertSame(InboundFileStatus::Failed, $file->status);
        $this->assertStringContainsString('Row 3: Amount is not a decimal amount', $file->error);
        $this->assertStringNotContainsString('SECRET-VALUE', $file->error);
        $this->assertSame(0, DB::table('wallet_transactions')->count());
    }

    public function test_a_transaction_file_with_a_cut_off_header_is_rejected(): void
    {
        $this->upload('transaction_20261106_000000_20261107_000000.csv', substr(self::TRANSACTION_HEADER, 0, 300)."\n");

        $this->artisan('etl:ingest')->assertFailed();

        $this->assertStringContainsString('Header is missing column(s)', InboundFile::sole()->error);
    }

    public function test_settlements_are_loaded_and_upserted(): void
    {
        $header = 'startDateTime;endDateTime;bankTransactionId;financialTransactionId;transferType;bankCode;bankAccountNumber;receiverFirstName;receiverSurname;receiverMSISDN;amount;currency;transactionStartDateTime;commitDateTime;manuallyFinished;manualCommitUserId;';
        $row = '20261120_000000;20261121_000000;11a22222-3333-4444-b5c6-dd7777eee88f;900001;WITHDRAWAL;0042;123456;OH Example Funding Account;;;25.00;USD;20261120_101500;20261120_101502;false;;';

        $this->upload('settlement-20261121_000000.csv', "{$header}\n{$row}\n", ageSeconds: 900);
        $this->upload('settlement-20261122_000000.csv', "{$header}\n", ageSeconds: 600);
        $this->upload('rejected_settlement-20261121_000000.csv', "not for this parser\n", ageSeconds: 300);

        $this->artisan('etl:ingest')->assertSuccessful();

        $settlement = DB::table('settlements')->sole();
        $this->assertSame('11a22222-3333-4444-b5c6-dd7777eee88f', $settlement->bank_transaction_id);
        $this->assertSame('2026-11-20 00:00:00', $settlement->window_start);
        $this->assertSame('25.0000', $settlement->amount);
        $this->assertSame('2026-11-20 10:15:02', $settlement->committed_at);
        $this->assertSame(0, $settlement->manually_finished);
        $this->assertNull($settlement->receiver_surname);
        $this->assertNull($settlement->manual_commit_user_id);
        $this->assertSame(
            InboundFileStatus::Unrecognized,
            InboundFile::where('filename', 'like', 'rejected_settlement%')->sole()->status,
        );
    }

    public function test_a_settlement_row_that_is_cut_short_is_rejected(): void
    {
        $header = 'startDateTime;endDateTime;bankTransactionId;financialTransactionId;transferType;bankCode;bankAccountNumber;receiverFirstName;receiverSurname;receiverMSISDN;amount;currency;transactionStartDateTime;commitDateTime;manuallyFinished;manualCommitUserId;';

        $this->upload('settlement-20261121_000000.csv', "{$header}\n20261120_000000;20261121_000000;11a22222-3333\n");

        $this->artisan('etl:ingest')->assertFailed();

        $this->assertStringContainsString('Row 2 does not end with the separator', InboundFile::sole()->error);
    }

    public function test_account_balances_are_kept_per_report_date(): void
    {
        $header = 'reportDate;accountId;accountHolderId;msisdn;profile;accountType;accountStatus;balance;currency;bankDomain;lastActivityTime;';

        $this->upload('user-account-balances-20261123_000000.csv', implode("\n", [
            $header,
            '20261123_000000;1000001;700001;;OH Player Account Profile;Mobile Money;ACTIVE;10.00;USD;OH;20261122_183000;',
            '20261123_000000;1000002;700002;;OH Player Account Profile;Mobile Money;DORMANT;0.00;USD;OH;;',
        ])."\n", ageSeconds: 900);
        $this->upload('user-account-balances-20261124_000000.csv', implode("\n", [
            $header,
            '20261124_000000;1000001;700001;;OH Player Account Profile;Mobile Money;ACTIVE;7.25;USD;OH;20261123_090000;',
        ])."\n", ageSeconds: 300);

        // A different report whose name merely starts the same way.
        $this->upload('user-account-balances-extended-20261124_000000.csv', "reportDate;accountId;\n", ageSeconds: 200);

        $this->artisan('etl:ingest')->assertSuccessful();
        $this->artisan('etl:process', ['--file' => InboundFile::orderBy('id')->first()->id])->assertSuccessful();

        $this->assertSame(
            InboundFileStatus::Unrecognized,
            InboundFile::where('filename', 'like', '%extended%')->sole()->status,
        );
        $this->assertSame(3, DB::table('account_balances')->count());
        $this->assertSame(
            ['10.0000', '7.2500'],
            DB::table('account_balances')->where('account_id', '1000001')->orderBy('reported_at')->pluck('balance')->all(),
        );
        $this->assertNull(DB::table('account_balances')->where('account_id', '1000002')->sole()->last_activity_at);
    }

    public function test_account_holders_hold_the_latest_snapshot(): void
    {
        $player = fn (string $status, string $city) => '"Pat","Example","700001","ID","X1234567","DRLC","2020-01-31","2028-01-31T00:00:00.000+01:00","1985-03-15","Canada","FEMALE","1 Example Street","Apt 2","","","Line 5","'.$city.'","Tester","'.$status.'","HaploosOHUserProfile","CA","US"';
        $service = '"OH Example Account","","examplefundingOH","USER","","","","","","","","","","","","","","","ACTIVE","External Service Provider Profile","",""';

        $this->upload('accountholderdata-2026-11-23T03:00:20.007-06:00.v2.csv', $player('ACTIVE', 'Columbus')."\n{$service}\n", ageSeconds: 900);
        $this->upload('accountholderdata-2026-11-24T03:00:20.018-06:00.v2.csv', $player('CLOSED', 'Dayton')."\n{$service}\n", ageSeconds: 300);

        $this->artisan('etl:ingest')->assertSuccessful();

        $this->assertSame(2, DB::table('account_holders')->count());

        $holder = DB::table('account_holders')->where('identity', '700001')->sole();
        $this->assertSame('ID', $holder->identity_type);
        $this->assertSame('Pat', $holder->first_name);
        $this->assertSame('1985-03-15', $holder->date_of_birth);
        $this->assertSame('DRLC', $holder->id_document_type);
        $this->assertSame('CLOSED', $holder->status);
        $this->assertSame('Dayton', $holder->city);
        $this->assertSame('2020-01-31', $holder->id_document_issued_on);
        $this->assertSame('2028-01-31', $holder->id_document_expires_on);
        $this->assertSame('Canada', $holder->country_of_birth);
        $this->assertSame('Line 5', $holder->address_line5);
        $this->assertSame('Tester', $holder->profession);
        $this->assertSame('CA', $holder->nationality);
        $this->assertSame('US', $holder->country_of_residence);
        $this->assertSame('2026-11-24 09:00:20', $holder->source_as_of);
        $this->assertStringNotContainsString('X1234567', json_encode($holder), 'ID numbers are not loaded.');

        $this->assertNull(DB::table('account_holders')->where('identity', 'examplefundingOH')->sole()->last_name);

        // Re-running the older snapshot must not bring the old state back.
        $this->artisan('etl:process', ['--file' => InboundFile::orderBy('id')->first()->id])->assertSuccessful();
        $this->assertSame('CLOSED', DB::table('account_holders')->where('identity', '700001')->sole()->status);
    }

    public function test_an_account_holder_row_with_the_wrong_number_of_columns_is_rejected(): void
    {
        $this->upload('accountholderdata-2026-11-24T03:00:20.018-06:00.v2.csv', '"Pat","Example","700001","ID"'."\n");

        $this->artisan('etl:ingest')->assertFailed();

        $this->assertStringContainsString('Row 1 has 4 fields; expected 22', InboundFile::sole()->error);
    }
}
