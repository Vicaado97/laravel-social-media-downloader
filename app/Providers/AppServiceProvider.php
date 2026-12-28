<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Queue::looping(function () {
            static $last = 0;
            if (time() - $last >= 20) {
                Cache::put('monitor:worker', now()->timestamp, 180);
                $last = time();
            }
        });

        foreach (['web-resolve' => 20, 'web-download' => 10, 'admin-login' => 5] as $group => $limit) {
            RateLimiter::for($group, fn (Request $request) => Limit::perMinute($limit)->by($group.':'.$request->ip()));
        }

        foreach (['browse' => 120, 'resolve' => 20, 'download' => 10] as $group => $perMinute) {
            RateLimiter::for($group, fn (Request $request) => Limit::perMinute($perMinute)->by($group.':'.($request->user()?->id ?? $request->ip()))
            );
        }
    }
}
