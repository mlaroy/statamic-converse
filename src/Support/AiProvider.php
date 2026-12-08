<?php

namespace Cascadia\StatamicConverse\Support;

/**
 * Which AI provider the bot uses: STATAMIC_CONVERSE_PROVIDER when set,
 * otherwise null, which leaves laravel/ai's own default (openai).
 */
class AiProvider
{
    public static function resolve(): ?string
    {
        $configured = trim((string) config('statamic-converse.provider'));

        return $configured !== '' ? $configured : null;
    }
}
