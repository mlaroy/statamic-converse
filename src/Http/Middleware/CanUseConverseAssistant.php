<?php

namespace Cascadia\StatamicConverse\Http\Middleware;

use Cascadia\StatamicConverse\Permissions;
use Closure;
use Illuminate\Http\Request;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the control panel chat's Converse endpoints: signed-in users who can
 * access the CP and have the "use converse assistant" permission.
 *
 * Used with 'web' and 'auth' instead of Statamic's statamic.cp.authenticated
 * group, which expects the CP's Inertia setup and breaks on Converse's JSON
 * and event-stream requests ("Only arrays and Traversables can be unpacked").
 */
class CanUseConverseAssistant
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Permissions::canUseAssistant(User::current()), 403);

        return $next($request);
    }
}
