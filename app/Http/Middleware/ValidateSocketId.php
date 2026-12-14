<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The socket id on /api/broadcasting/auth comes from the browser. The Pusher library
 * throws on a malformed one, which would surface as a 500; reject it as bad input instead.
 */
class ValidateSocketId
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->validate([
            'socket_id' => ['required', 'string', 'regex:/\A\d+\.\d+\z/'],
        ]);

        return $next($request);
    }
}
