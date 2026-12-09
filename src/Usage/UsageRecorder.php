<?php

namespace Cascadia\StatamicConverse\Usage;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\Edition;
use Illuminate\Container\Container;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Converse\ThreadContext;
use Throwable;

/**
 * Pro: records the tokens of every model call made in a Converse chat, as
 * the AI SDK reports them (input, the part read from a prompt cache, the
 * part written to it, and output). Providers that don't report cache
 * figures leave those empty. Recording never gets in the chat's way.
 */
class UsageRecorder
{
    public static function enabled(): bool
    {
        return Edition::isPro();
    }

    public function handle(StepCompleted $event): void
    {
        if (! static::enabled()) {
            return;
        }

        try {
            $thread = Container::getInstance()->make(ThreadContext::class)->thread();

            if (! $thread) {
                return;
            }

            $usage = $event->response->usage;
            $user = Container::getInstance()->make(ActingUser::class)->find();
            $cached = $usage instanceof TextUsage ? $usage->cacheReadInputTokens : null;
            $written = $usage instanceof TextUsage ? $usage->cacheWriteInputTokens : null;

            UsageRecord::query()->create([
                'user_id' => $user?->id(),
                'user_name' => $user ? ($user->name() ?: 'user '.$user->id()) : null,
                'channel' => $thread->connection(),
                'provider' => method_exists($event->provider, 'name') ? $event->provider->name() : null,
                'model' => $event->model,
                'input_tokens' => (int) $usage->inputTokens,
                'cached_input_tokens' => $cached,
                'cache_write_tokens' => $written,
                'output_tokens' => (int) $usage->outputTokens,
                'cost' => Prices::cost($event->model, (int) $usage->inputTokens, $cached, $written, (int) $usage->outputTokens),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
