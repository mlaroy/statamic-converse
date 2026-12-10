<?php

namespace Cascadia\StatamicConverse\Ai;

use Cascadia\StatamicConverse\Support\ApprovalAskers;
use Closure;
use Illuminate\Container\Container;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Unsubscribe;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

/**
 * Agent middleware: makes a run resumed by a chat app button (Slack's
 * Approve or Reject) look like the run that showed the card.
 *
 * Converse resumes on a thread built from the button, which is never
 * marked as a direct message. So Converse adds its channel-only tools
 * (ListUsers, Subscribe, Unsubscribe, GetChannel) that the person's own
 * direct message didn't have, and the tool list differs from when the card
 * was shown. Anthropic signs each thinking block against what came before
 * it (instructions, tools, earlier messages), so a different tool list
 * makes it refuse the request: "Invalid signature in thinking block ...
 * bound to a different conversation". The approved tool has already run by
 * then, but the reply after it fails.
 *
 * On such a resume this takes the channel-only tools out again, and drops
 * the thinking blocks from the history (Anthropic allows that; they're the
 * model's notes from before, not part of the conversation). Every other
 * run is left exactly as it is.
 *
 *     public function middleware(): array
 *     {
 *         return [new ResumeChatAppApprovals];
 *     }
 */
class ResumeChatAppApprovals
{
    /** Converse tools it only offers outside direct messages. */
    protected const CHANNEL_ONLY = [ListUsers::class, Subscribe::class, Unsubscribe::class, GetChannel::class];

    public function handle(PendingStep $step, Closure $next): mixed
    {
        return $next($this->adjust($step));
    }

    public function adjust(PendingStep $step): PendingStep
    {
        $thread = Container::getInstance()->make(ThreadContext::class)->thread();

        if (! $thread instanceof Thread || ! static::isButtonResume($thread)) {
            return $step;
        }

        $channelOnly = array_map(fn (string $class) => ToolNameResolver::resolve(new $class), self::CHANNEL_ONLY);

        return $step
            ->withTools(array_values(array_filter($step->tools, fn ($tool) => ! in_array(ToolNameResolver::resolve($tool), $channelOnly, true))))
            ->withMessages(array_map(fn ($message) => $this->withoutThinking($message), $step->messages));
    }

    /**
     * A thread from a chat app button that the add-on recognises as the
     * asker's direct message (or resumes for the asker).
     */
    public static function isButtonResume(Thread $thread): bool
    {
        $restored = ApprovalAskers::restore($thread);

        return $restored !== $thread && $restored->isDirectMessage() && ! $thread->isDirectMessage();
    }

    protected function withoutThinking(mixed $message): mixed
    {
        if (! $message instanceof AssistantMessage || $message->replayBlocks === []) {
            return $message;
        }

        $blocks = array_values(array_filter($message->replayBlocks, fn ($block) => ! is_array($block) || ! in_array($block['type'] ?? null, ['thinking', 'redacted_thinking'], true)));

        if (count($blocks) === count($message->replayBlocks)) {
            return $message;
        }

        return new AssistantMessage($message->content, $message->toolCalls, $blocks, $message->replayBlocksProvider);
    }
}
