<?php

namespace App\Providers;

use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\IsTenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use RuntimeException;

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
        // Non-commercial project: live Midtrans (real money) needs a second, deliberate switch, or the app does not start.
        if (config('services.midtrans.is_production') && ! config('services.midtrans.allow_production')) {
            throw new RuntimeException('MIDTRANS_IS_PRODUCTION=true ditolak: set MIDTRANS_ALLOW_PRODUCTION=true juga bila memang disengaja (proyek ini non-komersial, hanya sandbox).');
        }

        // per signed-in user (IP when somehow anonymous): each checkout creates orders and a Midtrans transaction
        RateLimiter::for('checkout', fn (Request $r) => Limit::perMinute(10)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('payment-token', fn (Request $r) => Limit::perMinute(20)->by($r->user()?->id ?: $r->ip()));

        // Re-apply role middleware on Livewire update requests, not only on the first page load.
        // https://livewire.laravel.com/docs/4.x/security#persistent-middleware
        Livewire::addPersistentMiddleware([IsAdmin::class, IsTenant::class]);
    }
}
