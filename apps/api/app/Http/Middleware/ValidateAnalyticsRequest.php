<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateAnalyticsRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(in_array($request->header('Origin'), config('cors.allowed_origins'), true), 403);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1024, 413);

        return $next($request);
    }
}
