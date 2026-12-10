<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\AnswerFailedApprovals;
use Cascadia\StatamicConverse\Support\ApprovalAskers;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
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
use Laravel\Converse\BotEvents\Action;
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
        Schema::create('test_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('statamic_id');
            $table->timestamps();
        });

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
     * The thread a Slack button resumes on, the way Converse builds it from
     * a real block_actions payload (SlackDriver::actionEvents, then
     * ConcurrencyManager::threadFor): the clicking user is on it, but an
     * Action is never marked as a direct message. Some paths have no user.
     */
    private function buttonThread(string $channel = 'test-channel', ?string $user = 'U0123'): Thread
    {
        return (new Thread('slack', $channel, '1796870985.728139'))
            ->withBot('assistant')
            ->withUser($user === null ? null : new ConverseUser($user, 'Mike'))
            ->withDirectMessage(false);
    }

    public function test_a_slack_approve_button_runs_the_tool_as_the_person_who_asked(): void
    {
        $this->entry('pages', 'about');
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');
        $request = new Request(['entries' => ['about']], 'call-slack-1');

        // The card, in the person's own direct message.
        $card = $this->inThread('slack', 'U0123', fn () => (new UnpublishEntries)->shouldRequestApproval($request));
        $this->assertNotNull($card);

        // The button: tools still listed, the approval check finds the asker, and it runs as them.
        app(ApprovalAskers::class)::reset();
        [$tools, $approval, $result] = app(ThreadContext::class)->for($this->buttonThread(), fn () => [
            $this->toolNames(),
            (new UnpublishEntries)->shouldRequestApproval($request),
            json_decode((new UnpublishEntries)->handle($request), true),
        ]);

        $this->assertContains(UnpublishEntries::class, $tools);
        $this->assertNotNull($approval);
        $this->assertSame('editor-2', $result['by'] ?? null, json_encode($result));
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_button_thread_without_a_user_also_resumes_as_the_asker(): void
    {
        $this->entry('pages', 'about');
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');
        $request = new Request(['entries' => ['about']], 'call-slack-2');

        $this->inThread('slack', 'U0123', fn () => (new UnpublishEntries)->shouldRequestApproval($request));
        ApprovalAskers::reset();

        $result = app(ThreadContext::class)->for($this->buttonThread(user: null), fn () => [
            $this->toolNames(),
            (new UnpublishEntries)->shouldRequestApproval($request),
            json_decode((new UnpublishEntries)->handle($request), true),
        ])[2];

        $this->assertSame('editor-2', $result['by'] ?? null, json_encode($result));
    }

    public function test_someone_else_in_a_channel_doesnt_get_the_askers_direct_message(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');
        $this->entry('pages', 'about');
        $this->inThread('slack', 'U0123', fn () => (new UnpublishEntries)->shouldRequestApproval(new Request(['entries' => ['about']], 'call-slack-3')));

        $tools = app(ThreadContext::class)->for($this->buttonThread(user: 'U-other'), fn () => $this->toolNames());

        $this->assertNotContains(UnpublishEntries::class, $tools);
    }

    public function test_a_button_with_no_card_behind_it_lists_no_write_tools_and_acts_for_nobody(): void
    {
        $this->staff('editor-2', ['access cp']);
        $this->linkSlack('U0123', 'editor-2');

        $tools = app(ThreadContext::class)->for($this->buttonThread('C-other'), fn () => $this->toolNames());

        $this->assertNotContains(UnpublishEntries::class, $tools);
        $this->expectException(CannotActException::class);
        app(ThreadContext::class)->for($this->buttonThread('C-other'), fn () => app(ActingUser::class)->resolve());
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
