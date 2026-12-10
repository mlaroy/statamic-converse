<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Support\CardArguments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Statamic\Facades\User;

/**
 * The readable version of an approval's arguments for the control panel's
 * Details (statamic-converse.card_arguments = readable).
 */
class CardArgumentsController
{
    public function show(Request $request): JsonResponse
    {
        $user = User::current();

        abort_unless(Permissions::canUseAssistant($user), 403);

        $arguments = json_decode((string) $request->query('arguments', '{}'), true);

        // The ids come from the query string, so entries are named only when
        // the signed-in user can view them.
        return response()->json([
            'arguments' => CardArguments::shown((string) $request->query('tool', ''), is_array($arguments) ? $arguments : [], $user) ?? [],
        ]);
    }
}
