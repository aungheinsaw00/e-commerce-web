<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isAdmin() || ! $request->user()->is_active) {
            abort(403, 'Unauthorized. Admin access required.');
        }

        return $next($request);
    }
}
