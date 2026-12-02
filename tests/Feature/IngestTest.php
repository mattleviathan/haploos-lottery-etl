<?php

namespace Tests\Feature;

use App\Enums\InboundFileStatus;
use App\Models\InboundFile;
use App\Models\OutboundFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Fixtures\LineCountingParser;
use Tests\TestCase;

class IngestTest extends TestCase
{
    use RefreshDatabase;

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
            'etl.parsers' => ['TEST_*.csv' => LineCountingParser::class],
        ]);

        LineCountingParser::$lines = [];
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root.'/gnupg')) {
            Process::run(['gpgconf', '--homedir', $this->root.'/gnupg', '--kill', 'gpg-agent']);
        }

        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    /** Drop a file into the inbound directory, old enough to count as fully uploaded. */
    private function upload(string $name, string $contents, int $ageSeconds = 600): string
    {
        $path = $this->root.'/inbound/'.$name;
        file_put_contents($path, $contents);
        touch($path, time() - $ageSeconds);

        return $path;
    }

    public function test_scan_registers_and_archives_a_new_file_once(): void
    {
        $this->upload('TEST_1.csv', "a\nb\n");

        $this->artisan('etl:scan')->assertSuccessful();
        $this->artisan('etl:scan')->assertSuccessful();

        $file = InboundFile::sole();
        $this->assertSame('TEST_1.csv', $file->filename);
        $this->assertSame(hash('sha256', "a\nb\n"), $file->sha256);
        $this->assertSame(InboundFileStatus::Discovered, $file->status);
        $this->assertFalse($file->encrypted);
        $this->assertSame("a\nb\n", file_get_contents($this->root.'/archive/'.$file->archived_path));
    }

    public function test_scan_leaves_files_that_may_still_be_uploading(): void
    {
        $this->upload('TEST_1.csv', 'partial', ageSeconds: 5);
        $this->upload('TEST_2.csv.filepart', 'partial');

        $this->artisan('etl:scan')->assertSuccessful();

        $this->assertSame(0, InboundFile::count());
    }

    public function test_a_resent_file_with_new_contents_is_registered_again(): void
    {
        $this->upload('TEST_1.csv', 'first');
        $this->artisan('etl:scan');

        $this->upload('TEST_1.csv', 'second');
        $this->artisan('etl:scan');

        $this->assertSame(2, InboundFile::where('filename', 'TEST_1.csv')->count());
    }

    public function test_ingest_loads_files_in_order_and_records_counts(): void
    {
        $this->upload('TEST_2.csv', "c\n", ageSeconds: 300);
        $this->upload('TEST_1.csv', "a\nb\n", ageSeconds: 900);

        $this->artisan('etl:ingest')->assertSuccessful();

        $this->assertSame(['a', 'b', 'c'], LineCountingParser::$lines);

        $first = InboundFile::where('filename', 'TEST_1.csv')->sole();
        $this->assertSame(InboundFileStatus::Processed, $first->status);
        $this->assertSame(2, $first->rows_total);
        $this->assertSame(2, $first->rows_loaded);
        $this->assertNotNull($first->processed_at);

        // Already-processed files are not loaded a second time.
        $this->artisan('etl:ingest')->assertSuccessful();
        $this->assertSame(['a', 'b', 'c'], LineCountingParser::$lines);
    }

    public function test_a_failed_file_rolls_back_without_blocking_later_files(): void
    {
        $this->upload('TEST_1.csv', "a\nBOOM\n", ageSeconds: 900);
        $this->upload('TEST_2.csv', "c\n", ageSeconds: 300);

        $this->artisan('etl:ingest')->assertFailed();

        $first = InboundFile::where('filename', 'TEST_1.csv')->sole();
        $this->assertSame(InboundFileStatus::Failed, $first->status);
        $this->assertStringContainsString('Bad line 2', $first->error);
        $this->assertSame(InboundFileStatus::Processed, InboundFile::where('filename', 'TEST_2.csv')->sole()->status);
        $this->assertSame(1, OutboundFile::count(), 'Only the good file\'s writes should have been kept.');

        // Once the file is fixed and re-sent, both load.
        $first->delete();
        $this->upload('TEST_1.csv', "a\n", ageSeconds: 900);
        $this->artisan('etl:ingest')->assertSuccessful();
        $this->assertSame(0, InboundFile::where('status', '!=', InboundFileStatus::Processed)->count());
    }

    public function test_files_with_no_parser_are_marked_unrecognized_without_blocking(): void
    {
        $this->upload('MYSTERY.dat', 'x', ageSeconds: 900);
        $this->upload('TEST_1.csv', "a\n", ageSeconds: 300);

        $this->artisan('etl:ingest')->assertSuccessful();

        $this->assertSame(InboundFileStatus::Unrecognized, InboundFile::where('filename', 'MYSTERY.dat')->sole()->status);
        $this->assertSame(InboundFileStatus::Processed, InboundFile::where('filename', 'TEST_1.csv')->sole()->status);
    }

    public function test_gpg_encrypted_files_are_decrypted_on_the_fly(): void
    {
        $this->createKeyring();
        $this->upload('plain.txt', "secret-1\nsecret-2\n");
        Process::run([
            'gpg', '--homedir', $this->root.'/gnupg', '--batch', '--trust-model', 'always',
            '--recipient', 'etl-test@example.test', '--output', $this->root.'/inbound/TEST_1.csv.gpg',
            '--encrypt', $this->root.'/inbound/plain.txt',
        ])->throw();
        unlink($this->root.'/inbound/plain.txt');
        touch($this->root.'/inbound/TEST_1.csv.gpg', time() - 600);

        $this->artisan('etl:ingest')->assertSuccessful();

        $file = InboundFile::sole();
        $this->assertTrue($file->encrypted);
        $this->assertSame(InboundFileStatus::Processed, $file->status);
        $this->assertSame(['secret-1', 'secret-2'], LineCountingParser::$lines);
        $this->assertStringNotContainsString(
            'secret-1',
            file_get_contents($this->root.'/archive/'.$file->archived_path),
            'The archive copy must stay encrypted.',
        );
    }

    public function test_a_file_that_fails_decryption_is_failed_and_rolled_back(): void
    {
        $this->createKeyring();
        $this->upload('TEST_1.csv.gpg', 'this is not a gpg message');

        $this->artisan('etl:ingest')->assertFailed();

        $file = InboundFile::sole();
        $this->assertSame(InboundFileStatus::Failed, $file->status);
        $this->assertStringContainsString('GpgException', $file->error);
        $this->assertSame(0, OutboundFile::count());
    }

    private function createKeyring(): void
    {
        $home = $this->root.'/gnupg';
        File::makeDirectory($home, 0700);

        Process::run([
            'gpg', '--homedir', $home, '--batch', '--pinentry-mode', 'loopback', '--passphrase', '',
            '--quick-generate-key', 'etl-test@example.test', 'default', 'default', 'never',
        ])->throw();

        config(['etl.gpg.home' => $home]);
    }
}
