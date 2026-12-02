<?php

namespace Tests\Feature;

use App\Models\InboundFile;
use App\Models\OutboundFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PiermontExportTest extends TestCase
{
    use RefreshDatabase;

    private int $fileId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('piermont');
        Storage::fake('archive');

        // Stand in for the lottery app's database with a second connection
        // to the test database holding just the columns we read.
        config(['database.connections.lottery' => config('database.connections.mysql')]);
        Schema::connection('lottery')->dropIfExists('users');
        Schema::connection('lottery')->create('users', function ($table) {
            $table->id();
            $table->string('ericsson_internal_id')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('address1')->nullable();
            $table->string('address2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('zip')->nullable();
            $table->timestamp('agreements_agreed_at')->nullable();
            $table->timestamps();
        });

        $this->fileId = InboundFile::create([
            'filename' => 'seed', 'sha256' => str_repeat('0', 64), 'size_bytes' => 0, 'encrypted' => false,
            'status' => 'processed', 'archived_path' => 'n/a', 'file_modified_at' => now(),
        ])->id;
    }

    protected function tearDown(): void
    {
        Schema::connection('lottery')->dropIfExists('users');
        DB::disconnect('lottery');

        parent::tearDown();
    }

    private function holder(string $id, array $overrides = []): void
    {
        DB::table('account_holders')->insert($overrides + [
            'identity_type' => 'ID', 'identity' => $id, 'first_name' => 'Pat', 'last_name' => 'Example',
            'date_of_birth' => '1985-03-15', 'gender' => 'FEMALE', 'address_line1' => '1 Example Street',
            'address_line2' => 'Apt 2', 'city' => 'Columbus', 'status' => 'ACTIVE',
            'profile' => 'HaploosOHUserProfile', 'country_of_residence' => 'US',
            'source_as_of' => '2026-12-02 09:00:20', 'inbound_file_id' => $this->fileId,
        ]);
    }

    private function lotteryUser(string $id, array $overrides = []): void
    {
        DB::connection('lottery')->table('users')->insert($overrides + [
            'ericsson_internal_id' => "ID:{$id}/ID", 'email' => 'pat@example.test', 'phone' => '6145550100',
            'state' => 'OH', 'zip' => '43004', 'agreements_agreed_at' => '2026-11-01 15:30:00',
            'created_at' => '2026-10-20 12:00:00',
        ]);
    }

    private function balance(string $accountId, string $holderId, string $reportedAt, string $balance, string $status = 'ACTIVE'): void
    {
        DB::table('account_balances')->insert([
            'reported_at' => $reportedAt, 'account_id' => $accountId, 'account_holder_id' => $holderId,
            'profile' => 'OH Player Account Profile', 'account_type' => 'Mobile Money', 'account_status' => $status,
            'balance' => $balance, 'currency' => 'USD', 'bank_domain' => 'OH', 'inbound_file_id' => $this->fileId,
        ]);
    }

    private function transaction(string $id, array $overrides = []): void
    {
        DB::table('wallet_transactions')->insert($overrides + [
            'transaction_id' => $id, 'transacted_at' => '2026-12-01 20:15:00', 'from_id' => '900001',
            'from_account' => 'FRI:9000001/MM', 'to_id' => '700001', 'to_account' => 'FRI:1000001/MM',
            'transfer_type' => 'TRANSFER', 'amount' => '25.00', 'currency' => 'USD', 'status' => 'COMMITTED',
            'source_as_of' => '2026-12-02 00:00:00', 'inbound_file_id' => $this->fileId,
        ]);
    }

    /** @return list<array<string, string>> The rows of a delivered file, keyed by column name. */
    private function delivered(string $filename): array
    {
        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(Storage::disk('piermont')->get($filename))));
        $header = array_shift($lines);

        return array_map(fn ($line) => array_combine($header, $line), $lines);
    }

    public function test_it_delivers_the_three_files_in_alloys_layout(): void
    {
        $this->holder('700001');
        $this->holder('900001', ['profile' => 'External Service Provider Profile', 'first_name' => 'OH Funding']);
        $this->lotteryUser('700001');
        $this->balance('1000001', '700001', '2026-12-01 00:00:00', '10.00');
        $this->balance('1000001', '700001', '2026-12-02 00:00:00', '35.25');
        $this->balance('9000001', '900001', '2026-12-02 00:00:00', '5000.00');
        $this->transaction('5000001');
        $this->transaction('5000002', ['from_id' => '900001', 'to_id' => '900002']);

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])->assertSuccessful();

        $person = $this->delivered('persons_2026-12-02.csv');
        $this->assertCount(1, $person, 'Service accounts are not persons.');
        $this->assertSame('person_created', $person[0]['event_type']);
        $this->assertSame('2026-12-02T09:00:20Z', $person[0]['timestamp']);
        $this->assertSame('700001', $person[0]['external_entity_id']);
        $this->assertSame('active', $person[0]['status']);
        $this->assertSame('female', $person[0]['gender']);
        $this->assertSame('1985-03-15', $person[0]['birth_date']);
        $this->assertSame('1 Example Street', $person[0]['addresses.0.line_1']);
        $this->assertSame('OH', $person[0]['addresses.0.state']);
        $this->assertSame('43004', $person[0]['addresses.0.postal_code']);
        $this->assertSame('US', $person[0]['addresses.0.country_code']);
        $this->assertSame('pat@example.test', $person[0]['emails.0.email_address']);
        $this->assertSame('+16145550100', $person[0]['phones.0.phone_number']);
        $this->assertSame('713290', $person[0]['NAICS Code']);
        $this->assertSame('', $person[0]['document_ssn']);

        $account = $this->delivered('accounts_2026-12-02.csv');
        $this->assertCount(1, $account);
        $this->assertSame('bank_account_created', $account[0]['event_type']);
        $this->assertSame('2026-12-02T00:00:00Z', $account[0]['timestamp']);
        $this->assertSame('1000001', $account[0]['external_account_id']);
        $this->assertSame('700001', $account[0]['entities.0.external_entity_id']);
        $this->assertSame('primary', $account[0]['entities.0.account_holder_type']);
        $this->assertSame('2026-11-01', $account[0]['opening_date']);
        $this->assertSame('Active', $account[0]['status']);
        $this->assertSame('3525', $account[0]['account_balance']);
        $this->assertSame('deposit', $account[0]['account_class']);

        $transaction = $this->delivered('transactions_2026-12-02.csv');
        $this->assertCount(1, $transaction, 'Movements with no cardholder side are not sent.');
        $this->assertSame('transaction', $transaction[0]['event_type']);
        $this->assertSame('2026-12-01T20:15:00Z', $transaction[0]['timestamp']);
        $this->assertSame('5000001', $transaction[0]['external_transaction_id']);
        $this->assertSame('2500', $transaction[0]['amount']);
        $this->assertSame('700001', $transaction[0]['external_entity_id']);
        $this->assertSame('1000001', $transaction[0]['external_account_id']);
        $this->assertSame('P2P', $transaction[0]['process_method']);
        $this->assertSame('Deposit', $transaction[0]['category']);
        $this->assertSame('TRANSFER', $transaction[0]['type_code']);
        $this->assertSame('Completed', $transaction[0]['status']);
        $this->assertSame('HAPLOOS', $transaction[0]['counterparty.external_counterparty_id']);
        $this->assertSame('Haploos', $transaction[0]['counterparty.account_name']);
        $this->assertSame('US', $transaction[0]['counterparty.country_code']);

        $ledger = OutboundFile::where('filename', 'transactions_2026-12-02.csv')->sole();
        $this->assertNotNull($ledger->sent_at);
        $this->assertSame(1, $ledger->rows_total);
        Storage::disk('archive')->assertExists($ledger->archived_path);
    }

    public function test_later_runs_send_only_new_and_changed_records(): void
    {
        $this->holder('700001');
        $this->holder('700002');
        $this->lotteryUser('700001');
        $this->lotteryUser('700002');
        $this->balance('1000001', '700001', '2026-12-02 00:00:00', '10.00');
        $this->transaction('5000001');

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])->assertSuccessful();

        // The next snapshot re-reads everyone, one person closes their
        // account, a balance moves and a new transaction arrives.
        DB::table('account_holders')->update(['source_as_of' => '2026-12-03 09:00:20']);
        DB::table('account_holders')->where('identity', '700002')->update(['status' => 'CLOSED']);
        $this->balance('1000001', '700001', '2026-12-03 00:00:00', '4.00');
        $this->transaction('5000002', ['transacted_at' => '2026-12-02 21:00:00']);

        $this->artisan('piermont:export', ['--date' => '2026-12-03'])->assertSuccessful();

        $persons = $this->delivered('persons_2026-12-03.csv');
        $this->assertSame(['700002'], array_column($persons, 'external_entity_id'));
        $this->assertSame('person_updated', $persons[0]['event_type']);
        $this->assertSame('inactive', $persons[0]['status']);

        $accounts = $this->delivered('accounts_2026-12-03.csv');
        $this->assertSame('bank_account_updated', $accounts[0]['event_type']);
        $this->assertSame('400', $accounts[0]['account_balance']);

        $this->assertSame(['5000002'], array_column($this->delivered('transactions_2026-12-03.csv'), 'external_transaction_id'));

        // With nothing new, the files still go out, with only a header.
        $this->artisan('piermont:export', ['--date' => '2026-12-04'])->assertSuccessful();
        $this->assertSame([], $this->delivered('persons_2026-12-04.csv'));
        Storage::disk('piermont')->assertExists('transactions_2026-12-04.csv');
    }

    public function test_fees_and_two_sided_transfers_become_separate_records(): void
    {
        $this->holder('700001');
        $this->holder('700002');
        $this->lotteryUser('700001');
        $this->lotteryUser('700002');
        $this->transaction('5000001', [
            'from_id' => '700001', 'from_account' => 'FRI:1000001/MM', 'from_fee' => '1.50',
            'to_id' => '700002', 'to_account' => 'FRI:1000002/MM', 'status' => 'FAILED',
        ]);
        $this->transaction('5000002', ['from_id' => '700001', 'from_account' => 'FRI:1000001/MM', 'to_id' => '900001', 'status' => 'SOMETHING_NEW']);

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])
            ->expectsOutputToContain('status that has no Alloy equivalent')
            ->assertSuccessful();

        $rows = collect($this->delivered('transactions_2026-12-02.csv'))->keyBy('external_transaction_id');

        $this->assertEqualsCanonicalizing(['5000001-from', '5000001-from-fee', '5000001-to', '5000002'], $rows->keys()->map(fn ($key) => (string) $key)->all());
        $this->assertSame('-2500', $rows['5000001-from']['amount']);
        $this->assertSame('Withdrawal', $rows['5000001-from']['category']);
        $this->assertSame('Rejected', $rows['5000001-from']['status']);
        $this->assertSame('2500', $rows['5000001-to']['amount']);
        $this->assertSame('1000002', $rows['5000001-to']['external_account_id']);
        $this->assertSame('-150', $rows['5000001-from-fee']['amount']);
        $this->assertSame('Internal', $rows['5000001-from-fee']['process_method']);
        $this->assertSame('Service Charge', $rows['5000001-from-fee']['category']);
        $this->assertSame('TRANSFER_FEE', $rows['5000001-from-fee']['type_code']);
        $this->assertSame('', $rows['5000002']['status']);
        $this->assertSame('SOMETHING_NEW', $rows['5000002']['status_detail']);
    }

    public function test_transfer_types_are_classified_for_alloy(): void
    {
        $this->holder('700001');
        $this->lotteryUser('700001');
        $spend = ['from_id' => '700001', 'from_account' => 'FRI:1000001/MM', 'to_id' => '900001', 'to_account' => 'FRI:9000001/MM'];

        $this->transaction('1', $spend + ['transfer_type' => 'CARD_DEBIT', 'status' => 'COMPLETED']);
        $this->transaction('2', ['transfer_type' => 'CARD_DEBIT_REVERSAL', 'status' => 'ONGOING']);
        $this->transaction('3', ['transfer_type' => 'CUSTOM_PAYOUT']);
        $this->transaction('4', $spend + ['transfer_type' => 'REVERSAL_FEE']);
        $this->transaction('5', ['transfer_type' => 'ADJUSTMENT']);

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])->assertSuccessful();

        $rows = collect($this->delivered('transactions_2026-12-02.csv'))
            ->mapWithKeys(fn ($row) => [$row['external_transaction_id'] => [$row['process_method'], $row['category'], $row['is_reversal'], $row['status']]]);

        $this->assertSame(['Card', 'Purchase', '0', 'Completed'], $rows[1]);
        $this->assertSame(['Card', 'Purchase Return', '1', 'Pending'], $rows[2]);
        $this->assertSame(['P2P', 'Deposit', '0', 'Completed'], $rows[3]);
        $this->assertSame(['Internal', 'Service Charge', '0', 'Completed'], $rows[4]);
        $this->assertSame(['', 'Adjustment', '0', 'Completed'], $rows[5]);
    }

    public function test_ericsson_times_are_converted_from_the_configured_timezone(): void
    {
        config(['piermont.ericsson_timezone' => 'America/Chicago']);
        $this->holder('700001');
        $this->lotteryUser('700001');
        $this->transaction('5000001');

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])->assertSuccessful();

        $this->assertSame('2026-12-02T02:15:00Z', $this->delivered('transactions_2026-12-02.csv')[0]['timestamp']);
    }

    public function test_a_person_without_a_lottery_user_is_sent_with_gaps_and_reported(): void
    {
        $this->holder('700001');
        $this->balance('1000001', '700001', '2026-11-20 00:00:00', '1.00');
        $this->balance('1000001', '700001', '2026-12-02 00:00:00', '1.00');

        $this->artisan('piermont:export', ['--date' => '2026-12-02'])
            ->expectsOutputToContain('Persons with no matching lottery user')
            ->assertSuccessful();

        $this->assertSame('', $this->delivered('persons_2026-12-02.csv')[0]['addresses.0.state']);
        $this->assertSame('2026-11-20', $this->delivered('accounts_2026-12-02.csv')[0]['opening_date']);
    }

    public function test_dry_run_and_no_upload_send_nothing_and_a_sent_file_is_never_replaced(): void
    {
        $this->holder('700001');
        $this->lotteryUser('700001');

        $this->artisan('piermont:export', ['--date' => '2026-12-02', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, OutboundFile::count());
        $this->assertSame([], Storage::disk('archive')->allFiles());

        $this->artisan('piermont:export', ['--date' => '2026-12-02', '--no-upload' => true])->assertSuccessful();
        $this->assertSame([], Storage::disk('piermont')->allFiles());
        $this->assertNull(OutboundFile::where('filename', 'persons_2026-12-02.csv')->sole()->sent_at);
        $this->assertSame(0, DB::table('outbound_records')->count());

        // The real run still treats everything as unsent.
        $this->artisan('piermont:export', ['--date' => '2026-12-02'])->assertSuccessful();
        $this->assertCount(1, $this->delivered('persons_2026-12-02.csv'));

        // Running again the same day must not overwrite what Alloy has.
        DB::table('account_holders')->update(['status' => 'CLOSED']);
        $this->artisan('piermont:export', ['--date' => '2026-12-02'])
            ->expectsOutputToContain('already sent, skipped')
            ->assertSuccessful();
        $this->assertSame('active', $this->delivered('persons_2026-12-02.csv')[0]['status']);
    }
}
