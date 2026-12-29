<?php

namespace App\Modules\Admin\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        // Re-read the row so disabling or revoking takes effect on the next request.
        $admin = $guard->user()?->fresh();
        abort_unless($admin !== null, 401, 'Unauthenticated.');

        $session = $request->session();
        $now = now()->getTimestamp();

        $valid = $admin->is_active
            && $admin->mfa_enabled
            && $session->get('admin.version') === $admin->session_version
            && $now - (int) $session->get('admin.seen_at') <= config('admin.idle_minutes') * 60
            && $now - (int) $session->get('admin.signed_in_at') <= config('admin.absolute_minutes') * 60;

        if (! $valid) {
            $guard->logout();
            $session->invalidate();
            abort(401, 'Your session has ended. Sign in again.');
        }

        $session->put('admin.seen_at', $now);
        $guard->setUser($admin);

        return $next($request);
    }
}
