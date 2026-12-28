<?php

namespace App\Http\Middleware;

use App\Media\Client;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class BrowserClient
{
    public function handle(Request $request, Closure $next)
    {
        $identity = $request->session()->get('browser_client');
        if (! $identity) {
            $identity = Str::random(40);
            $request->session()->put('browser_client', $identity);
        }
        $client = Client::temporary('web', $identity);
        $request->setUserResolver(fn () => $client);

        return $next($request);
    }
}
