<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ThrottleCardEvents
{
    public function handle(Request $request, Closure $next): Response
    {
        $limiter = new RateLimiter(Cache::store('analytics'));
        $address = hash_hmac('sha256', (string) $request->ip(), config('app.key'));
        $limits = [
            'ip:'.$address => config('analytics.rate_limits.per_ip'),
            'card:'.$address.':'.hash('sha256', (string) $request->route('slug')) => config('analytics.rate_limits.per_card_ip'),
        ];
        foreach ($limits as $key => $maximum) {
            if ($limiter->tooManyAttempts($key, $maximum)) {
                return response()->json(['message' => 'Too many attempts.'], 429, [
                    'Retry-After' => max(1, $limiter->availableIn($key)),
                    'Cache-Control' => 'no-store',
                ]);
            }
        }
        foreach ($limits as $key => $maximum) {
            $limiter->hit($key, 60);
        }

        return $next($request);
    }
}
