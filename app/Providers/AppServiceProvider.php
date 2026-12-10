<?php

namespace App\Providers;

use App\Models\Penilaian;
use App\Observers\PenilaianObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Penilaian::observe(PenilaianObserver::class);
    }
}
