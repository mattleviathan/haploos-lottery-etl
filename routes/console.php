<?php

use Illuminate\Support\Facades\Schedule;

// Pick up new Ericsson files and load them. Runs from the single cron entry
// `* * * * * php artisan schedule:run` on the SFTP host.
Schedule::command('etl:ingest')
    ->everyFifteenMinutes()
    ->withoutOverlapping(expiresAt: 120);
