<?php

namespace App\Providers;

use App\Etl\Gpg;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Gpg::class, fn () => new Gpg(
            config('etl.gpg.binary'),
            config('etl.gpg.home'),
            config('etl.gpg.passphrase'),
        ));
    }

    public function boot(): void
    {
        //
    }
}
