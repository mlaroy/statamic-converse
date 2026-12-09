<?php

namespace Cascadia\StatamicConverse;

use Statamic\Contracts\Auth\User as StatamicUser;

class Permissions
{
    public const USE_ASSISTANT = 'use converse assistant';

    /** Pro: see everyone's changes in the change log (everyone sees their own). */
    public const VIEW_CHANGES = 'view converse changes';

    /** Pro: see everyone's assistant usage and the spending caps. */
    public const VIEW_USAGE = 'view converse usage';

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
     * Pro: whether the change log shows this person everyone's changes.
     * It needs the assistant permission plus its own (super users have both).
     */
    public static function canViewChanges(?StatamicUser $user): bool
    {
        return self::canUseAssistant($user) && ($user->isSuper() || $user->hasPermission(self::VIEW_CHANGES));
    }

    /**
     * Pro: whether the Usage page shows this person everyone's usage.
     */
    public static function canViewUsage(?StatamicUser $user): bool
    {
        return self::canUseAssistant($user) && ($user->isSuper() || $user->hasPermission(self::VIEW_USAGE));
    }
}
