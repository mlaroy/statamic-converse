<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Ai\KeepFilesOnServer;
use Cascadia\StatamicConverse\Support\AnswerFailedApprovals;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Cascadia\StatamicConverse\Tools\UploadAttachment;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;

/**
 * Slack approvals: the add-on's own middleware leaves signed thinking and
 * attachments alone, and a failed answer is explained accurately.
 */
class ChatAppResumeTest extends TestCase
{
    protected ?string $edition = 'pro';

    private const SIGNED = ['type' => 'thinking', 'thinking' => '', 'signature' => 'CAQS4wgKEAgUGAI4AUIIdGhpbmtpbmc'];

    /**
     * @return array{0: list<mixed>, 1: list<string>}
     */
    private function through(Thread $thread): array
    {
        $history = [
            new UserMessage('Put this on the Home page', [Image::fromBase64(base64_encode('jpg'), 'image/jpeg')->as('img_5265.jpg')]),
            new AssistantMessage('', collect([new ToolCall('toolu_1', 'upload_attachment', [])]), [self::SIGNED, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'upload_attachment', 'input' => []]], 'anthropic'),
        ];
        $tools = [new SearchEntries, new UnpublishEntries, new ListUsers];

        $sent = null;
        app(ThreadContext::class)->for($thread, function () use ($history, $tools, &$sent) {
            (new KeepFilesOnServer)->handle(new PendingStep(1, false, 'anthropic', 'claude', null, $history, $tools, null, null), function (PendingStep $step) use (&$sent) {
                $sent = $step;

                return null;
            });
        });

        return [$sent->messages, array_map(fn ($tool) => ToolNameResolver::resolve($tool), $sent->tools), $history];
    }

    public function test_an_ordinary_turn_passes_signed_thinking_and_attachments_through_unchanged(): void
    {
        [$messages, $tools, $history] = $this->through(new Thread('slack', 'D123', 'ts', new ConverseUser('U0123'), directMessage: true));

        $this->assertSame($history[0], $messages[0]);
        $this->assertSame($history[1], $messages[1]);
        $this->assertSame(self::SIGNED, $messages[1]->replayBlocks[0]);
        $this->assertContains('ListUsers', $tools);
    }

    /**
     * A button answer whose resume runs this callback; returns what the
     * person was sent.
     *
     * @return list<string>
     */
    private function answer(\Closure $resume, mixed &$result = null): array
    {
        $sent = [];
        $thread = \Mockery::mock(Thread::class);
        $thread->shouldReceive('send')->andReturnUsing(function ($text) use (&$sent) {
            $sent[] = $text;

            return \Mockery::mock(SentMessage::class);
        });
        $action = \Mockery::mock(Action::class);
        $action->shouldReceive('thread')->andReturn($thread);

        $result = (new AnswerFailedApprovals)->handle($action, $resume);

        return $sent;
    }

    public function test_a_failed_button_answer_is_explained_and_logged(): void
    {
        $reported = [];
        app(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        });

        $sent = $this->answer(fn () => throw new \RuntimeException('No such tool'), $result);

        $this->assertNull($result);
        $this->assertStringContainsString('Something went wrong while answering that approval', $sent[0]);
        $this->assertContains('No such tool', $reported);
    }

    public function test_when_the_approved_change_ran_the_failure_message_says_so(): void
    {
        $sent = $this->answer(function () {
            event(new ToolInvoked('inv', 'tool-inv', \Mockery::mock(Agent::class), new UploadAttachment, [], json_encode(['uploaded' => ['path' => 'photos/img_5265.jpg']]), 0.1));

            throw new \RuntimeException('Invalid signature in thinking block');
        });

        $this->assertSame("The upload went through (photos/img_5265.jpg). But I hit an error before I could finish, so anything else you asked for in that message hasn't been done yet. Ask me to carry on.", $sent[0]);
        $this->assertStringContainsString('may not have gone through', AnswerFailedApprovals::message([]));
    }
}
