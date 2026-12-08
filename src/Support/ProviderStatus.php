<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statamic\Contracts\Auth\User;
use Throwable;

/**
 * Plain-language messages for the two ways the chat can't reply: no API key
 * for the provider (checked before anyone types), and a provider error during
 * a reply (recorded when it's reported, then explained on request).
 *
 * Super users get the details they need to fix it; everyone else gets a short
 * "ask your administrator". Nothing here ever includes a key or a raw response.
 */
class ProviderStatus
{
    /** .env variable each common provider reads its key from (laravel/ai's config/ai.php). */
    public const KEY_VARIABLES = [
        'openai' => 'OPENAI_API_KEY',
        'anthropic' => 'ANTHROPIC_API_KEY',
        'gemini' => 'GEMINI_API_KEY',
        'mistral' => 'MISTRAL_API_KEY',
        'xai' => 'XAI_API_KEY',
        'deepseek' => 'DEEPSEEK_API_KEY',
        'groq' => 'GROQ_API_KEY',
        'openrouter' => 'OPENROUTER_API_KEY',
        'cohere' => 'COHERE_API_KEY',
        'azure' => 'AZURE_OPENAI_API_KEY',
    ];

    /** Providers that work without a key. */
    public const KEYLESS = ['ollama', 'bedrock'];

    public const CACHE_KEY = 'statamic-converse.last-provider-error';

    /** How long a recorded provider error is used to explain a failed reply. */
    public const RECENT_SECONDS = 300;

    public static function provider(): string
    {
        return AiProvider::resolve() ?? (string) config('ai.default', 'openai');
    }

    public static function label(string $provider): string
    {
        return match ($provider) {
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'gemini' => 'Google Gemini',
            'xai' => 'xAI',
            'deepseek' => 'DeepSeek',
            'openrouter' => 'OpenRouter',
            default => ucfirst($provider),
        };
    }

    public static function keyVariable(string $provider): string
    {
        return self::KEY_VARIABLES[$provider] ?? "the {$provider} key in config/ai.php";
    }

    public static function hasKey(?string $provider = null): bool
    {
        $provider ??= self::provider();

        return in_array($provider, self::KEYLESS, true) || filled(config("ai.providers.{$provider}.key"));
    }

    /**
     * Shown on the Assistant page in place of a chat that can't work yet.
     */
    public static function setupProblem(?User $user): ?string
    {
        $provider = self::provider();

        if (self::hasKey($provider)) {
            return null;
        }

        if (! $user?->isSuper()) {
            return "The assistant isn't set up yet. Ask your site administrator to finish the setup.";
        }

        $label = self::label($provider);
        $variable = self::keyVariable($provider);

        return "The assistant can't reply yet: there's no API key for {$label}. Add {$variable} to your .env file, or set STATAMIC_CONVERSE_PROVIDER to use a different provider. See \"Choosing an AI provider\" in the add-on's README.";
    }

    /**
     * Remember the latest provider failure, so a failed reply can be explained.
     * Called from the exception handler; never stores the exception message.
     */
    public static function record(Throwable $e): void
    {
        $type = match (true) {
            $e instanceof InvalidApiKeyException => 'key',
            $e instanceof InsufficientCreditsException => 'credits',
            $e instanceof RateLimitedException => 'rate',
            $e instanceof ProviderOverloadedException, $e instanceof ProviderConnectionException => 'unavailable',
            default => null,
        };

        if ($type === null) {
            return;
        }

        $provider = $e instanceof InvalidApiKeyException ? $e->provider : self::provider();

        Cache::put(self::CACHE_KEY, ['type' => $type, 'provider' => $provider, 'at' => now()->timestamp], self::RECENT_SECONDS);
    }

    /**
     * The message for a reply that just failed.
     */
    public static function failedReply(?User $user): string
    {
        $generic = "The assistant couldn't reply just now. Try again, or let your site administrator know if it keeps happening.";

        if (! $user?->isSuper()) {
            return self::hasKey() ? $generic : "The assistant isn't set up yet. Ask your site administrator to finish the setup.";
        }

        if (! self::hasKey()) {
            return (string) self::setupProblem($user);
        }

        $last = Cache::get(self::CACHE_KEY);
        $recent = is_array($last) && (now()->timestamp - (int) ($last['at'] ?? 0)) <= self::RECENT_SECONDS;

        if (! $recent) {
            return "The assistant couldn't reply. The details are in storage/logs/laravel.log.";
        }

        $label = self::label((string) $last['provider']);
        $variable = self::keyVariable((string) $last['provider']);

        return match ($last['type']) {
            'key' => "The assistant couldn't reply: {$label} rejected the API key. Check {$variable} in .env. (Details are in storage/logs/laravel.log.)",
            'credits' => "The assistant couldn't reply: your {$label} account is out of credit. Top it up in your {$label} account.",
            'rate' => "The assistant couldn't reply: {$label}'s usage limit was reached. Wait a minute and try again, or raise the limit in your {$label} account.",
            'unavailable' => "The assistant couldn't reply: {$label} didn't respond. Try again in a moment.",
            default => "The assistant couldn't reply. The details are in storage/logs/laravel.log.",
        };
    }
}
