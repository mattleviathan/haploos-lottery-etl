<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class EtlIngest extends Command
{
    protected $signature = 'etl:ingest';

    protected $description = 'Scan for new Ericsson files, then load everything pending';

    public function handle(): int
    {
        $this->call('etl:scan');

        return $this->call('etl:process');
    }
}
