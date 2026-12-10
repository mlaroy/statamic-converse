<?php

namespace Cascadia\StatamicConverse\Support;

use Closure;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Contracts\BotEvent;
use Throwable;

/**
 * Bot middleware: when answering an approval card with a chat app button
 * fails, the person hears about it instead of watching the card sit there.
 * The error still goes to the site's log.
 *
 *     Converse::agent('assistant', SiteAssistant::class)
 *         ->connections(['cp', 'slack'])
 *         ->middleware(AnswerFailedApprovals::class);
 */
class AnswerFailedApprovals
{
    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! $event instanceof Action) {
            return $next($event);
        }

        try {
            return $next($event);
        } catch (Throwable $e) {
            report($e);

            rescue(fn () => $event->thread()->send('Something went wrong while answering that approval, so it may not have gone through. Please check, then ask me again.'), report: false);

            return null;
        }
    }
}
