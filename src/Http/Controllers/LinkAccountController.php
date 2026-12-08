<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\Accounts\StatamicAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Converse\Http\Controllers\Accounts\LinkAccountController as ConverseLinkAccountController;
use Statamic\Facades\User;

/**
 * Converse's link page, taught about Statamic users. Converse links the
 * signed-in user as an Eloquent model; a Statamic site's user is often a
 * flat file, so it links that user's StatamicAccount instead.
 */
class LinkAccountController extends ConverseLinkAccountController
{
    protected function account(Request $request): Model
    {
        // The CP guard, the same one AuthenticateForLinking checks with User::current().
        $user = $request->user(config('statamic.users.guards.cp', 'web')) ?? abort(401);

        if ($user instanceof Model) {
            return $user;
        }

        return StatamicAccount::for(User::fromUser($user) ?? abort(403));
    }
}
