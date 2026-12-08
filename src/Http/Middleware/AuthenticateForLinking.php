<?php

namespace Cascadia\StatamicConverse\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * For Converse's account link pages. A Statamic site usually has no front-end
 * "login" route, so guests go to the control panel login and come back here.
 */
class AuthenticateForLinking
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! User::current()) {
            return redirect()->guest(cp_route('login'));
        }

        return $next($request);
    }
}
