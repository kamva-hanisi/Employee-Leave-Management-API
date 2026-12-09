<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireHr
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->role === 'hr', 403);

        return $next($request);
    }
}
