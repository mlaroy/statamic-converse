<?php

namespace Cascadia\StatamicConverse;

use Statamic\Contracts\Auth\User as StatamicUser;

class Permissions
{
    public const USE_ASSISTANT = 'use converse assistant';

    /** Pro: see every change the assistant asked to make, by anyone. */
    public const VIEW_CHANGES = 'view converse changes';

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

    /**
     * Pro: the change record shows everyone's changes, so it needs the
     * assistant permission plus its own (super users have both).
     */
    public static function canViewChanges(?StatamicUser $user): bool
    {
        return self::canUseAssistant($user) && ($user->isSuper() || $user->hasPermission(self::VIEW_CHANGES));
    }
}
