<?php

namespace Cascadia\StatamicConverse\ChangeLog;

use Cascadia\StatamicConverse\Support\Edition;

/**
 * Pro: the change record. This is the one switch: the recorder, the CP page,
 * its permission and its migration all ask here.
 */
class ChangeLog
{
    public static function enabled(): bool
    {
        return Edition::isPro();
    }
}
