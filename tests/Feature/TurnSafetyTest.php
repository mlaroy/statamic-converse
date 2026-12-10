<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\AnswerFailedApprovals;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\SlackDriver;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Entry;

/**
 * Turns nobody asked for, shared channels, and which connections can name
 * an application user.
 */
class TurnSafetyTest extends TestCase
{
    private function scheduled(string $connection): Thread
    {
        // Converse runs schedules and $thread->prompt() as an anonymous user.
        return $connection === 'cp'
            ? new Thread('cp', 'Statamic\\Auth\\File\\User:editor-1', 'test-thread', ConverseUser::anonymous(), directMessage: true)
            : new Thread($connection, 'D123', 'test-thread', ConverseUser::anonymous(), directMessage: true);
    }

    private function toolNames(): array
    {
        app(ToolRegistry::class)->register(RenameEntry::class);

        return array_map(fn ($tool) => $tool::class, app(ToolRegistry::class)->tools());
    }

    private function linkSlack(string $chatId, string $statamicId): void
    {
        if (! Schema::hasTable('test_accounts')) {
            Schema::create('test_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('statamic_id');
                $table->timestamps();
            });
        }

        app(AccountLinker::class)->link('slack', new ConverseUser($chatId), LinkedAccount::create(['statamic_id' => $statamicId]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function connections(): array
    {
        return ['cp' => ['cp'], 'slack' => ['slack']];
    }

    #[DataProvider('connections')]
    public function test_scheduled_turns_get_no_write_tools_and_act_for_nobody(string $connection): void
    {
        $this->staff('editor-1', ['access cp', 'use converse assistant'], super: true);

        $tools = app(ThreadContext::class)->for($this->scheduled($connection), fn () => $this->toolNames());

        $this->assertContains(SearchEntries::class, $tools);
        $this->assertNotContains(PublishEntries::class, $tools);
        $this->assertNotContains(UnpublishEntries::class, $tools);
        $this->assertNotContains(RenameEntry::class, $tools);
        $this->assertFalse((new PublishEntries)->shouldRegister($this->scheduled($connection)));

        $this->expectException(CannotActException::class);
        $this->expectExceptionMessage('No one is signed in');
        app(ThreadContext::class)->for($this->scheduled($connection), fn () => app(ActingUser::class)->resolve());
    }

    public function test_a_person_on_the_cp_gets_the_write_tools(): void
    {
        $user = $this->staff('editor-1', super: true);

        $tools = $this->as($user, fn () => $this->toolNames());

        $this->assertContains(PublishEntries::class, $tools);
        $this->assertContains(RenameEntry::class, $tools);
    }

    public function test_the_reason_says_no_one_is_signed_in_when_nobody_can_be_resolved(): void
    {
        $this->entry('pages', 'about', published: false);

        $request = new Request(['entries' => ['about']], 'call-unlinked');
        $approval = $this->inThread('slack', 'U-unlinked', fn () => (new PublishEntries)->shouldRequestApproval($request));
        $result = $this->inThread('slack', 'U-unlinked', fn () => json_decode((new PublishEntries)->handle($request), true));

        // No card to answer; the model hears why instead.
        $this->assertNull($approval);
        $this->assertStringContainsString("isn't connected to a Statamic user", $result['error']);
    }

    public function test_chat_app_channels_are_refused_by_default(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries']);
        $this->linkSlack('U0123', 'editor-2');

        $search = $this->inThread('slack', 'U0123', fn () => json_decode((new SearchEntries)->handle(new Request([])), true), directMessage: false);
        $tools = $this->inThread('slack', 'U0123', fn () => $this->toolNames(), directMessage: false);
        $inDm = $this->inThread('slack', 'U0123', fn () => app(ActingUser::class)->resolve());

        $this->assertStringContainsString('only work in direct messages', $search['error']);
        $this->assertNotContains(PublishEntries::class, $tools);
        $this->assertSame('editor-2', $inDm->id());
    }

    public function test_channels_can_be_turned_on(): void
    {
        config(['statamic-converse.channels' => true]);
        $this->staff('editor-2', ['access cp']);
        $this->linkSlack('U0123', 'editor-2');

        $user = $this->inThread('slack', 'U0123', fn () => app(ActingUser::class)->resolve(), directMessage: false);

        $this->assertSame('editor-2', $user->id());
    }

    public function test_only_the_addons_web_connection_names_an_app_user(): void
    {
        config(['converse.connections.public' => ['driver' => 'web']]);
        $this->staff('editor-1', ['access cp'], super: true);
        $thread = new Thread('public', 'Statamic\\Auth\\File\\User:editor-1', 'test-thread', directMessage: true);

        $this->expectException(CannotActException::class);
        app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve());
    }

    public function test_a_web_owner_that_isnt_a_user_type_is_refused(): void
    {
        // Another model whose key happens to equal a Statamic user's id.
        $this->staff('editor-1', ['access cp'], super: true);
        $thread = new Thread('cp', LinkedAccount::class.':editor-1', 'test-thread', directMessage: true);

        $this->expectExceptionMessage("can't tell who is asking");
        app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve());
    }

    /**
     * A block_actions payload the way Slack sends it for a button clicked
     * in a message (Slack's interactivity payload shape).
     *
     * @return array<string, mixed>
     */
    private function blockActions(string $channel, string $channelName, string $user = 'U0123', string $actionId = 'converse_approve'): array
    {
        return [
            'type' => 'block_actions',
            'user' => ['id' => $user, 'username' => 'mike', 'name' => 'mike', 'team_id' => 'T1'],
            'api_app_id' => 'A1',
            'container' => ['type' => 'message', 'message_ts' => '1796878402.327309', 'channel_id' => $channel, 'is_ephemeral' => false, 'thread_ts' => '1796870985.728139'],
            'channel' => ['id' => $channel, 'name' => $channelName],
            'message' => ['type' => 'message', 'ts' => '1796878402.327309', 'thread_ts' => '1796870985.728139', 'text' => 'Approval required'],
            'actions' => [['action_id' => $actionId, 'block_id' => 'b1', 'value' => 'token-123', 'type' => 'button', 'action_ts' => '1796878410.111111']],
        ];
    }

    /**
     * The thread Converse resumes on for that click: the event's thread with
     * the clicking user and the event's direct message flag
     * (ConcurrencyManager::threadFor).
     *
     * @return array{0: Action, 1: Thread}
     */
    private function clicked(array $payload): array
    {
        // A Slack connection and a bot on it, as a site has them.
        config(['converse.connections.slack' => ['driver' => 'slack', 'token' => 'xoxb-test', 'signing_secret' => 'secret']]);
        Converse::agent('assistant', TestAgent::class)->connections(['slack']);
        $driver = app(ConverseManager::class)->instance('slack');
        $action = iterator_to_array((fn () => $this->actionEvents($payload))->call($driver), false)[0];
        $thread = $action->thread()->withBot('assistant')->withUser($action->user())->withDirectMessage($action->isDirectMessage());

        return [$action, $thread];
    }

    public function test_the_add_on_uses_its_slack_driver_for_slack_connections(): void
    {
        config(['converse.connections.slack-test' => ['driver' => 'slack', 'token' => 'xoxb-test', 'signing_secret' => 'secret']]);

        $this->assertInstanceOf(SlackDriver::class, app(ConverseManager::class)->instance('slack-test'));
    }

    public function test_a_slack_button_from_a_dm_resumes_with_the_same_tools_and_runs_as_the_person(): void
    {
        $this->entry('pages', 'about');
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');
        $request = new Request(['entries' => ['about']], 'call-slack-1');

        // The person's own message in their DM shows the card.
        $message = new Thread('slack', 'D0CQHES3VHT', '1796870985.728139', new ConverseUser('U0123', 'mike'), directMessage: true, bot: 'assistant');
        $original = app(ThreadContext::class)->for($message, fn () => [$this->toolNames(), (new UnpublishEntries)->shouldRequestApproval($request)]);

        // Their Approve click from that DM.
        [$action, $thread] = $this->clicked($this->blockActions('D0CQHES3VHT', 'directmessage'));
        [$tools, $approval, $result] = app(ThreadContext::class)->for($thread, fn () => [
            $this->toolNames(),
            (new UnpublishEntries)->shouldRequestApproval($request),
            json_decode((new UnpublishEntries)->handle($request), true),
        ]);

        $this->assertTrue($action->isDirectMessage());
        $this->assertSame($original[0], $tools);
        $this->assertSame(
            app(ThreadContext::class)->for($message, fn () => Toolset::default()->map(fn ($tool) => $tool::class)->all()),
            app(ThreadContext::class)->for($thread, fn () => Toolset::default()->map(fn ($tool) => $tool::class)->all()),
        );
        $this->assertNotNull($approval);
        $this->assertSame('editor-2', $result['by'] ?? null, json_encode($result));
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_slack_button_in_a_channel_stays_a_channel(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');

        [$action, $thread] = $this->clicked($this->blockActions('C0123GENERAL', 'general'));

        $this->assertFalse($action->isDirectMessage());
        $this->assertNotContains(UnpublishEntries::class, app(ThreadContext::class)->for($thread, fn () => $this->toolNames()));
    }

    public function test_a_click_acts_for_whoever_clicked_never_the_asker(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant']);
        $this->staff('other', ['access cp', 'use converse assistant']);
        $this->linkSlack('U0123', 'editor-2');
        $this->linkSlack('U0456', 'other');

        // Converse itself only lets the asker answer the card; if anyone else's
        // click got through, it would act as them, never as the asker.
        [, $thread] = $this->clicked($this->blockActions('D0CQHES3VHT', 'directmessage', user: 'U0456'));
        $this->assertSame('other', app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve())->id());

        [, $thread] = $this->clicked($this->blockActions('D0CQHES3VHT', 'directmessage', user: 'U-NOT-LINKED'));
        $this->expectException(CannotActException::class);
        app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve());
    }

    public function test_only_a_d_channel_id_makes_a_click_a_direct_message(): void
    {
        // The channel name alone isn't trusted.
        $this->assertFalse(SlackDriver::isDirectMessageChannel($this->blockActions('C0123GENERAL', 'directmessage')));
        [$action] = $this->clicked($this->blockActions('C0123GENERAL', 'directmessage'));
        $this->assertFalse($action->isDirectMessage());

        // Without a channel object, the container's channel id still counts.
        $payload = $this->blockActions('D0CQHES3VHT', 'directmessage');
        unset($payload['channel']);
        $this->assertTrue(SlackDriver::isDirectMessageChannel($payload));
        $this->assertTrue(SlackDriver::isDirectMessageChannel($this->blockActions('D0CQHES3VHT', 'some-name')));
    }

    public function test_a_failed_button_answer_is_explained_and_logged(): void
    {
        $sent = [];
        $thread = \Mockery::mock(Thread::class);
        $thread->shouldReceive('send')->andReturnUsing(function ($text) use (&$sent) {
            $sent[] = $text;

            return \Mockery::mock(SentMessage::class);
        });
        $action = \Mockery::mock(Action::class);
        $action->shouldReceive('thread')->andReturn($thread);
        $reported = [];
        app(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        });

        $result = (new AnswerFailedApprovals)->handle($action, fn () => throw new \RuntimeException('No such tool'));

        $this->assertNull($result);
        $this->assertStringContainsString('Something went wrong while answering that approval', $sent[0]);
        $this->assertContains('No such tool', $reported);
    }
}
