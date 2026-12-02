<?php

namespace App\Console\Commands;

use App\Enums\InboundFileStatus;
use App\Etl\FileProcessor;
use App\Models\InboundFile;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class EtlProcess extends Command
{
    protected $signature = 'etl:process {--file= : Ledger id of a single file to (re)process, whatever its status}';

    protected $description = 'Decrypt and load registered Ericsson files, oldest first';

    public function handle(FileProcessor $processor): int
    {
        $files = $this->option('file')
            ? InboundFile::whereKey($this->option('file'))->get()
            : InboundFile::pending()->get();

        $failed = 0;

        foreach ($files as $file) {
            $parser = $processor->parserFor($file);

            if (! $parser) {
                $file->update(['status' => InboundFileStatus::Unrecognized]);
                $this->warn("No parser for {$file->filename}; skipped.");

                continue;
            }

            try {
                $result = $processor->process($file, $parser);
            } catch (Throwable $e) {
                $file->update([
                    'status' => InboundFileStatus::Failed,
                    'parser' => $parser,
                    'error' => Str::limit($e::class.': '.$e->getMessage(), 2000),
                ]);

                report($e);
                $this->error("Failed {$file->filename}: {$e->getMessage()}");
                $failed++;

                // Carry on: no parser depends on an earlier file having
                // loaded, so one bad file must not hold up the rest. It
                // stays pending and is retried on every run.
                continue;
            }

            $this->line("Loaded {$file->filename}: {$result->rowsLoaded}/{$result->rowsTotal} rows");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
