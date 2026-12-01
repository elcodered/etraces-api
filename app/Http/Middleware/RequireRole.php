<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless($request->user()?->hasAccessRole(...$roles) && $request->user()?->status === 'approved', 403, 'You do not have access to this resource.');

        return $next($request);
    }
}
