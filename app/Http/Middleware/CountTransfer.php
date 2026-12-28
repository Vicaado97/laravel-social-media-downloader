<?php

namespace App\Http\Middleware;

use App\Models\ServiceSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class CountTransfer
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->isMethod('GET') && $response instanceof BinaryFileResponse && $response->isSuccessful()) {
            ServiceSetting::charge((int) $response->headers->get('Content-Length'));
        }

        return $response;
    }
}
