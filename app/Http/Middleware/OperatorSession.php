<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OperatorSession
{
    public static function stamp(object $operator): string
    {
        return hash_hmac('sha256', $operator->id.':'.$operator->password, config('app.key'));
    }

    public function handle(Request $request, Closure $next)
    {
        $session = $request->session();
        $id = $session->get('operator_id');
        $operator = $id ? DB::table('operators')->find($id) : null;
        if (! $operator || ! hash_equals(self::stamp($operator), (string) $session->get('operator_stamp'))
            || $session->get('operator_until', 0) < now()->timestamp) {
            $session->forget(['operator_id', 'operator_stamp', 'operator_until']);

            return $request->routeIs('admin.overview', 'admin.telegram', 'admin.profiles', 'admin.system') ? redirect()->route('admin.login') : response('', 401);
        }
        $request->attributes->set('operator', $operator);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
