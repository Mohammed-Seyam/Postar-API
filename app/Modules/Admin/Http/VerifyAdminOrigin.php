<?php

namespace App\Modules\Admin\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the Control Center's own origin may call the admin API. Other
 * postar.blog subdomains are "same-site", so SameSite cookies alone would let
 * script injected there act as a signed-in administrator.
 */
class VerifyAdminOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->headers->get('Origin') === config('admin.origin'), 403, 'Origin not allowed.');

        return $next($request);
    }
}
