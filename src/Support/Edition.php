<?php

namespace Cascadia\StatamicConverse\Support;

use Statamic\Facades\Addon;

/**
 * Which edition of the add-on the site runs: "free" (the default) or "pro".
 *
 * Statamic picks it from config/statamic/editions.php
 * ('addons' => ['mlaroy/statamic-converse' => 'pro']) and falls back to the
 * first edition in composer.json when nothing (or something unknown) is set.
 * Statamic checks the license itself; nothing here does.
 */
class Edition
{
    public const PACKAGE = 'mlaroy/statamic-converse';

    public const FREE = 'free';

    public const PRO = 'pro';

    public static function current(): string
    {
        return Addon::get(self::PACKAGE)?->edition() ?: self::FREE;
    }

    public static function isPro(): bool
    {
        return self::current() === self::PRO;
    }
}
