<?php

namespace App\Console\Commands;

use App\Etl\InboundScanner;
use Illuminate\Console\Command;

class EtlScan extends Command
{
    protected $signature = 'etl:scan';

    protected $description = 'Register newly uploaded Ericsson files in the ledger and archive them';

    public function handle(InboundScanner $scanner): int
    {
        $files = $scanner->scan();

        foreach ($files as $file) {
            $this->line("Registered {$file->filename} ({$file->size_bytes} bytes)");
        }

        $this->info(count($files).' new file(s).');

        return self::SUCCESS;
    }
}
