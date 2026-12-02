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

                // The files are deltas: loading later ones over a gap would
                // corrupt the data, so stop until this one is fixed.
                return self::FAILURE;
            }

            $this->line("Loaded {$file->filename}: {$result->rowsLoaded}/{$result->rowsTotal} rows");
        }

        return self::SUCCESS;
    }
}
