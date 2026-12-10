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
        abort_unless(Permissions::canUseAssistant(User::current()), 403);

        $arguments = json_decode((string) $request->query('arguments', '{}'), true);

        return response()->json([
            'arguments' => CardArguments::shown((string) $request->query('tool', ''), is_array($arguments) ? $arguments : []) ?? [],
        ]);
    }
}
