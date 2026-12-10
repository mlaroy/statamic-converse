<?php

namespace Cascadia\StatamicConverse\Usage;

use Cascadia\StatamicConverse\Support\ActingUser;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\ThreadContext;
use Throwable;

/**
 * Pro bot middleware: stops a new message politely, before the model is
 * called, once the person or the site has reached this month's spending
 * cap, and gives one heads-up at 80%. Answers to approval cards (buttons in
 * chat apps, the control panel's approve and reject) always go through, so
 * nothing is cut off half way.
 *
 *     Converse::agent('assistant', SiteAssistant::class)
 *         ->connections(['cp', 'slack'])
 *         ->middleware(EnforceSpendingCaps::class);
 */
class EnforceSpendingCaps
{
    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! Caps::enabled() || ! ($event instanceof Message || $event instanceof Command) || $this->isApprovalAnswer($event)) {
            return $next($event);
        }

        $thread = $event->thread();
        $context = Container::getInstance()->make(ThreadContext::class);
        $user = rescue(fn () => $context->for($thread, fn () => Container::getInstance()->make(ActingUser::class)->find()), null, report: false);

        if (! $user) {
            return $next($event);
        }

        $status = Caps::status($user);

        if ($status['reached']) {
            $thread->send($status['reached_by'] === 'site'
                ? "The assistant has reached this site's limit for the month. It resets on ".Caps::resetsOn().'. Ask an admin to raise it.'
                : "You've reached this month's assistant limit. It resets on ".Caps::resetsOn().'. Ask an admin to raise it.');

            return null;
        }

        $warnAt = (float) config('statamic-converse.caps.warn_at', 0.8);

        if ($status['fraction'] !== null && $status['fraction'] >= $warnAt
            && Cache::add('statamic-converse:cap-warning:'.now()->format('Y-m').':'.$user->id(), true, now()->endOfMonth())) {
            rescue(fn () => $thread->send('Heads up: '.(int) floor($status['fraction'] * 100).'% of this month\'s assistant limit is used. It resets on '.Caps::resetsOn().'.'), report: false);
        }

        return $next($event);
    }

    /**
     * Whether this event answers an approval card that is really waiting.
     * In the terminal (and chat apps without buttons) the answer is a "yes"
     * or "no", which only counts while the thread has a pending approval,
     * the same check Converse makes before it treats a reply as an answer
     * (AgentRunner::resolveApprovalReply). Without that check a capped
     * person's ordinary "ok" would get a full model turn. The control panel
     * chat sends its answer as a "resume" with decisions for the pending
     * tool calls.
     */
    protected function isApprovalAnswer(BotEvent $event): bool
    {
        if ($event instanceof Message && Approval::decisionFromReply($event->text()) !== null && $this->hasPendingApproval($event)) {
            return true;
        }

        try {
            $request = Container::getInstance()->make('request');
        } catch (Throwable) {
            return false;
        }

        $resume = $request->input('resume');
        $decisions = is_array($resume) ? AgentUserInteraction::decisionsFrom($resume) : null;

        if (! $decisions instanceof Decisions) {
            return false;
        }

        // Converse refuses decisions that don't match the thread's pending
        // approvals before this runs; checked again here so a stray "resume"
        // never skips the cap. True when the store can't tell (Converse's own
        // answer then).
        return (bool) rescue(fn () => Container::getInstance()->make(WebTranscript::class)->approvalsMatch($event->thread(), $decisions), true, report: false);
    }

    protected function hasPendingApproval(BotEvent $event): bool
    {
        return (bool) rescue(fn () => Container::getInstance()->make(ConversationStore::class)->pendingApproval($event->thread()) !== null, false, report: false);
    }
}
