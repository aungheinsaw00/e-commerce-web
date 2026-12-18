<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->hasActiveMembership()) {
            if ($request->expectsJson()) {
                abort(403, 'An active membership is required.');
            }

            return redirect()->route('membership.show')
                ->with('error', 'Activate or renew your membership to access member shopping.');
        }

        return $next($request);
    }
}
