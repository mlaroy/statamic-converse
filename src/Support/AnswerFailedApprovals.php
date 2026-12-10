<?php

namespace Cascadia\StatamicConverse\Support;

use Cascadia\StatamicConverse\Tools\Concerns\WritesAsStatamicUser;
use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Contracts\BotEvent;
use Stringable;
use Throwable;

/**
 * Bot middleware: when answering an approval card with a chat app button
 * fails, the person hears about it instead of watching the card sit there.
 * If the approved change itself went through and only the reply after it
 * failed, it says so, and that the rest of the request hasn't been done.
 * The error still goes to the site's log.
 *
 *     Converse::agent('assistant', SiteAssistant::class)
 *         ->connections(['cp', 'slack'])
 *         ->middleware(AnswerFailedApprovals::class);
 */
class AnswerFailedApprovals
{
    /** @var list<array{tool: string, result: mixed}>|null Write tools that ran while answering a card. */
    protected static ?array $ran = null;

    /** The event dispatcher the listener is on (a new app in tests needs it again). */
    protected static ?int $listening = null;

    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! $event instanceof Action) {
            return $next($event);
        }

        static::listen();
        static::$ran = [];

        try {
            return $next($event);
        } catch (Throwable $e) {
            report($e);

            $ran = static::$ran ?? [];
            rescue(fn () => $event->thread()->send(static::message($ran)), report: false);

            return null;
        } finally {
            static::$ran = null;
        }
    }

    /**
     * @param  list<array{tool: string, result: mixed}>  $ran
     */
    public static function message(array $ran): string
    {
        $done = array_values(array_filter(array_map(fn (array $call) => static::describe($call['tool'], $call['result']), $ran)));

        if ($done === []) {
            return 'Something went wrong while answering that approval, so it may not have gone through. Please check, then ask me again.';
        }

        return implode(' ', $done).' But I hit an error before I could finish, so anything else you asked for in that message hasn\'t been done yet. Ask me to carry on.';
    }

    protected static function listen(): void
    {
        $dispatcher = spl_object_id(Event::getFacadeRoot());

        if (static::$listening === $dispatcher) {
            return;
        }

        static::$listening = $dispatcher;

        Event::listen(ToolInvoked::class, function (ToolInvoked $event): void {
            if (static::$ran !== null && in_array(WritesAsStatamicUser::class, class_uses_recursive($event->tool), true)) {
                static::$ran[] = ['tool' => ToolNameResolver::resolve($event->tool), 'result' => $event->result];
            }
        });
    }

    /**
     * "The upload went through (photos/x.jpg)." for a call that succeeded.
     */
    protected static function describe(string $tool, mixed $result): ?string
    {
        $data = is_string($result) || $result instanceof Stringable ? json_decode((string) $result, true) : null;

        if (! is_array($data) || isset($data['error'])) {
            return null;
        }

        $titles = fn (array $items) => collect($items)->map(fn ($item) => is_array($item) ? ($item['title'] ?? null) : $item)->filter()->take(5)->implode(', ');

        return match (true) {
            isset($data['uploaded']['path']) => "The upload went through ({$data['uploaded']['path']}).",
            isset($data['replaced']['path']) => "The file was replaced ({$data['replaced']['path']}).",
            isset($data['reused']['path']) => "It used the file already in the library ({$data['reused']['path']}).",
            ! empty($data['published']) => 'Published: '.$titles($data['published']).'.',
            ! empty($data['unpublished']) => 'Unpublished: '.$titles($data['unpublished']).'.',
            isset($data['created']['title']) => "Created the draft \"{$data['created']['title']}\".",
            isset($data['entry']['title']) => "The change to \"{$data['entry']['title']}\" went through.",
            default => Str::headline($tool).' went through.',
        };
    }
}
