<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only lets Paddle's published webhook IPs reach the webhook routes.
 *
 * The IP list is never hard-coded: it is fetched from Paddle's /ips endpoint
 * (live or sandbox, following PADDLE_SANDBOX), cached, and refreshed. If a
 * refresh fails we keep using the last good list. If we have no list at all we
 * answer 503 so Paddle retries, rather than silently letting traffic through.
 *
 * NOTE: this uses $request->ip(). If the app sits behind a proxy/CDN, configure
 * trusted proxies so that value is the real client IP, otherwise Paddle's
 * deliveries would look like they come from the proxy.
 */
class VerifyPaddleIp
{
    private const CACHE_KEY = 'paddle:webhook_ips';

    private const LAST_GOOD_KEY = 'paddle:webhook_ips:last_good';

    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('paddle.ip_allowlist', 'enforce');

        if ($mode === 'off' || app()->environment('local', 'testing')) {
            return $next($request);
        }

        $cidrs = $this->paddleCidrs();
        $ip = (string) $request->ip();

        if ($cidrs === []) {
            Log::error('Paddle webhook IP allowlist unavailable (no cached or fetched list).', ['ip' => $ip, 'mode' => $mode]);

            return $mode === 'enforce'
                ? response()->json(['error' => 'Service unavailable.'], 503)
                : $next($request);
        }

        if ($this->ipAllowed($ip, $cidrs)) {
            return $next($request);
        }

        Log::warning('Paddle webhook from non-Paddle IP.', ['ip' => $ip, 'mode' => $mode, 'path' => $request->path()]);

        if ($mode === 'enforce') {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private function paddleCidrs(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $base = config('paddle.sandbox') ? 'https://sandbox-api.paddle.com' : 'https://api.paddle.com';

        try {
            $response = Http::timeout(5)->acceptJson()->get($base.'/ips');
            $cidrs = $response->successful() ? ($response->json('data.ipv4_cidrs') ?? []) : [];
            $cidrs = array_values(array_filter($cidrs, 'is_string'));

            if ($cidrs !== []) {
                Cache::put(self::CACHE_KEY, $cidrs, (int) config('paddle.ip_cache_ttl', 21600));
                Cache::forever(self::LAST_GOOD_KEY, $cidrs);

                return $cidrs;
            }

            Log::warning('Paddle /ips returned no usable addresses.', ['status' => $response->status()]);
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Paddle IPs: '.$e->getMessage());
        }

        $lastGood = Cache::get(self::LAST_GOOD_KEY);
        if (is_array($lastGood) && $lastGood !== []) {
            // Keep serving the last good list for a short while before retrying the fetch.
            Cache::put(self::CACHE_KEY, $lastGood, 300);

            return $lastGood;
        }

        return [];
    }

    /**
     * @param  list<string>  $cidrs
     */
    private function ipAllowed(string $ip, array $cidrs): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $ipLong = ip2long($ip);

        foreach ($cidrs as $cidr) {
            [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');
            $subnetLong = ip2long($subnet);
            $bits = (int) $bits;

            if ($subnetLong === false || $bits < 0 || $bits > 32) {
                continue;
            }

            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits)) & 0xFFFFFFFF;

            if (($ipLong & $mask) === ($subnetLong & $mask)) {
                return true;
            }
        }

        return false;
    }
}
