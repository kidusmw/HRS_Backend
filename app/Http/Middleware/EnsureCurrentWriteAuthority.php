<?php

namespace App\Http\Middleware;

use App\Support\CurrentWriteAuthority;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCurrentWriteAuthority
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            CurrentWriteAuthority::requireCurrent($request);
        }

        return $next($request);
    }
}
