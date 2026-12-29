<?php

namespace App\Modules\Admin\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAdminCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            abort_unless(
                hash_equals((string) $request->session()->token(), (string) $request->header('X-CSRF-TOKEN')),
                419, 'Security token expired. Reload the page.'
            );
        }

        return $next($request);
    }
}
