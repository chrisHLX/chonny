<?php

namespace App\Http\Middleware;

use App\Support\V2;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * With V2 on (local only, config/v2.php), a signed-out visit to the local site is signed in as the V2
 * account, so Your Games and its V2 tabs open straight away. Never runs anywhere V2::on() is false.
 */
class V2SignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (V2::on() && Auth::guest() && ($user = V2::user())) {
            Auth::login($user);
        }

        return $next($request);
    }
}
