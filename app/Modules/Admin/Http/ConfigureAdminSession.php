<?php

namespace App\Modules\Admin\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Must run before the cookie and session middleware of the admin group. */
class ConfigureAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('admin');

        config([
            'session.cookie' => config('admin.session_cookie'),
            'session.domain' => null,
            'session.path' => '/',
            'session.same_site' => 'strict',
            'session.secure' => config('admin.secure_cookie'),
            'session.http_only' => true,
            'session.partitioned' => false,
            'session.lifetime' => config('admin.idle_minutes'),
            'session.expire_on_close' => true,
        ]);
        // The store may already exist (it keeps the name it was built with).
        app('session')->driver()->setName(config('admin.session_cookie'));

        $correlationId = (string) Str::uuid();
        $request->attributes->set('correlation_id', $correlationId);

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $correlationId);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
