<?php

namespace Cascadia\StatamicConverse\Support;

/**
 * Which AI provider the bot uses. laravel/ai's own default is "openai" and
 * can't be set from .env, so a site with only an Anthropic key would fail.
 * Uses config('statamic-converse.provider') when set, otherwise the first of
 * these providers with an API key in config/ai.php, otherwise laravel/ai's default.
 */
class AiProvider
{
    /** Checked in this order when no provider is configured. */
    public const AUTO_DETECT = ['anthropic', 'openai', 'gemini', 'xai', 'mistral', 'deepseek', 'groq'];

    public static function resolve(): ?string
    {
        if ($configured = config('statamic-converse.provider')) {
            return $configured;
        }

        foreach (self::AUTO_DETECT as $provider) {
            if (filled(config("ai.providers.{$provider}.key"))) {
                return $provider;
            }
        }

        return null;
    }
}
