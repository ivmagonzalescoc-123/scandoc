<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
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
        // The mobile app reads resources as plain objects, without a "data" wrapper.
        JsonResource::withoutWrapping();

        // The limit per email holds even if a proxy hides or fakes the caller's address.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('email:'.(is_string($request->input('email')) ? strtolower($request->input('email')) : '')),
            Limit::perMinute(30)->by('ip:'.($request->header('CF-Connecting-IP') ?? $request->ip())),
        ]);
    }
}
