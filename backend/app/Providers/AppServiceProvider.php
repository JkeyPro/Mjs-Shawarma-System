<?php

namespace App\Providers;

use App\Services\Routing\JustRoutingProvider;
use App\Services\Routing\RoutingProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RoutingProvider::class, JustRoutingProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Routing is bound through RoutingProvider::class in register().
    }
}
