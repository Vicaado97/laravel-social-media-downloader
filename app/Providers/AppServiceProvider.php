<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach (['browse' => 120, 'resolve' => 20, 'download' => 10] as $group => $perMinute) {
            RateLimiter::for($group, fn (Request $request) =>
                Limit::perMinute($perMinute)->by($group.':'.($request->user()?->id ?? $request->ip()))
            );
        }
    }
}
