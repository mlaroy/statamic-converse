<?php

namespace Cascadia\StatamicConverse\Tests\Fixtures;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * A site's own agent that lists its tools directly in tools(), the way the
 * README shows (new \App\Ai\Tools\YourTool), without the registry.
 */
class SiteAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    /** @var array<int, class-string> */
    public static array $tools = [];

    public function instructions(): Stringable|string
    {
        return 'You help editors.';
    }

    public function tools(): iterable
    {
        return array_map(fn (string $class) => new $class, static::$tools);
    }
}
