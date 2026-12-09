<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;
use PHPUnit\Framework\Attributes\DataProvider;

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
}
