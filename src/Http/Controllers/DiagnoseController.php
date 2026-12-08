<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Support\ProviderStatus;
use Illuminate\Http\JsonResponse;
use Statamic\Facades\User;

/**
 * Explains a failed reply in plain language. The chat asks for this when a
 * reply fails, since Converse only reports "An error occurred."
 */
class DiagnoseController
{
    public function __invoke(): JsonResponse
    {
        $user = User::current();

        abort_unless(Permissions::canUseAssistant($user), 403);

        return response()->json(['message' => ProviderStatus::failedReply($user)]);
    }
}
