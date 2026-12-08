<?php

namespace Cascadia\StatamicConverse\Tests\Fixtures;

use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

class TestAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function instructions(): Stringable|string
    {
        return 'You help editors.';
    }

    public function tools(): iterable
    {
        return app(ToolRegistry::class)->tools();
    }
}
