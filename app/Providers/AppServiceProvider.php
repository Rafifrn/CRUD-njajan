<?php

namespace App\Providers;

use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\IsTenant;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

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
        // Re-apply role middleware on Livewire update requests, not only on the first page load.
        // https://livewire.laravel.com/docs/4.x/security#persistent-middleware
        Livewire::addPersistentMiddleware([IsAdmin::class, IsTenant::class]);
    }
}
