<?php

namespace Cascadia\StatamicConverse;

use Statamic\Contracts\Auth\User as StatamicUser;

class Permissions
{
    public const USE_ASSISTANT = 'use converse assistant';

    /**
     * Super users, or users who can access the CP and use the assistant.
     */
    public static function canUseAssistant(?StatamicUser $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuper() || ($user->hasPermission('access cp') && $user->hasPermission(self::USE_ASSISTANT));
    }
}
