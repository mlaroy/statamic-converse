<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\AnswerFailedApprovals;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

/**
 * When answering a card with a chat app button fails, the person hears
 * what actually happened.
 */
class ChatAppResumeTest extends TestCase
{
    protected ?string $edition = null;

    private const SIGNED = ['type' => 'thinking', 'thinking' => '', 'signature' => 'CAQS4wgKEAgUGAI4AUIIdGhpbmtpbmc'];

    public function test_when_the_approved_change_ran_the_failure_message_says_so(): void
    {
        $sent = [];
        $thread = \Mockery::mock(Thread::class);
        $thread->shouldReceive('send')->andReturnUsing(function ($text) use (&$sent) {
            $sent[] = $text;

            return \Mockery::mock(SentMessage::class);
        });
        $action = \Mockery::mock(Action::class);
        $action->shouldReceive('thread')->andReturn($thread);

        (new AnswerFailedApprovals)->handle($action, function () {
            event(new ToolInvoked('inv', 'tool-inv', \Mockery::mock(Agent::class), new UnpublishEntries, [], json_encode(['unpublished' => [['title' => 'About']]]), 0.1));

            throw new \RuntimeException('Invalid signature in thinking block');
        });

        $this->assertSame("Unpublished: About. But I hit an error before I could finish, so anything else you asked for in that message hasn't been done yet. Ask me to carry on.", $sent[0]);
        $this->assertStringContainsString('may not have gone through', AnswerFailedApprovals::message([]));
    }
}
