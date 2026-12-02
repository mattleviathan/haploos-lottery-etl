<?php

namespace App\Console\Commands;

use App\Piermont\Exporter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PiermontExport extends Command
{
    protected $signature = 'piermont:export
        {--date= : Date for the file names (YYYY-MM-DD); defaults to today}
        {--dry-run : Only report what would be sent; write and send nothing}
        {--no-upload : Write the files to the archive for inspection, but do not send them}';

    protected $description = 'Build the persons, accounts and transactions files for Piermont and deliver them';

    public function handle(Exporter $exporter): int
    {
        $date = $this->option('date') ? Carbon::createFromFormat('!Y-m-d', $this->option('date')) : today();
        $dryRun = (bool) $this->option('dry-run');
        $upload = ! $dryRun && ! $this->option('no-upload');

        $summaries = $exporter->run($date, write: ! $dryRun, upload: $upload);

        $this->table(['File', 'Current records', 'New', 'Changed', 'Result'], array_map(fn ($s) => [
            $s['filename'],
            $s['skipped'] ? '-' : $s['total'],
            $s['skipped'] ? '-' : $s['created'],
            $s['skipped'] ? '-' : $s['updated'],
            match (true) {
                $s['skipped'] => 'already sent, skipped',
                $dryRun => 'dry run',
                $upload => 'sent',
                default => 'written to archive, not sent',
            },
        ], $summaries));

        foreach ($summaries as $summary) {
            foreach ($summary['warnings'] as $message => $count) {
                $this->warn("{$summary['type']}: {$message}: {$count}");
            }
        }

        return self::SUCCESS;
    }
}
