<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who is asking, per connection: the signed-in user on web and terminal
 * connections, the linked account on chat apps, nobody otherwise.
 */
class ActingUserTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function appUserConnections(): array
    {
        return ['cp (web driver)' => ['cp'], 'terminal' => ['terminal']];
    }

    #[DataProvider('appUserConnections')]
    public function test_web_and_terminal_threads_act_as_the_signed_in_statamic_user(string $connection): void
    {
        $this->staff('editor-1', ['access cp']);

        $user = $this->inThread($connection, 'editor-1', fn () => app(ActingUser::class)->resolve());

        $this->assertSame('editor-1', $user->id());
    }

    public function test_an_unknown_id_on_a_web_thread_is_refused(): void
    {
        $this->expectException(CannotActException::class);

        $this->inThread('cp', 'nobody', fn () => app(ActingUser::class)->resolve());
    }

    public function test_a_guest_is_refused(): void
    {
        $this->expectExceptionMessage("can't tell who is asking");

        $this->inThread('cp', '', fn () => app(ActingUser::class)->resolve());
    }

    public function test_outside_a_conversation_nobody_is_acting(): void
    {
        $this->expectExceptionMessage('only works inside a chat');

        app(ActingUser::class)->resolve();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function chatApps(): array
    {
        return ['slack' => ['slack', 'U0123SLACK'], 'telegram' => ['telegram', '987654321']];
    }

    private function link(string $connection, string $chatId, string $statamicId): void
    {
        if (! Schema::hasTable('test_accounts')) {
            Schema::create('test_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('statamic_id');
                $table->timestamps();
            });
        }

        app(AccountLinker::class)->link($connection, new ConverseUser($chatId), LinkedAccount::create(['statamic_id' => $statamicId]));
    }

    #[DataProvider('chatApps')]
    public function test_a_linked_chat_account_acts_as_its_statamic_user(string $connection, string $chatId): void
    {
        $this->staff('editor-2', ['access cp']);
        $this->link($connection, $chatId, 'editor-2');

        $user = $this->inThread($connection, $chatId, fn () => app(ActingUser::class)->resolve());

        $this->assertSame('editor-2', $user->id());
    }

    #[DataProvider('chatApps')]
    public function test_an_unlinked_chat_account_is_refused_even_if_its_id_matches_a_statamic_user(string $connection, string $chatId): void
    {
        // A chat id that happens to equal a Statamic user id must not act as that user.
        $this->staff('editor-3', ['access cp'], super: true);

        try {
            $this->inThread($connection, 'editor-3', fn () => app(ActingUser::class)->resolve());
            $this->fail('An unlinked chat account was allowed to act.');
        } catch (CannotActException $e) {
            $this->assertStringContainsString($connection, $e->getMessage());
            $this->assertStringContainsString("isn't connected to a Statamic user", $e->getMessage());
        }
    }

    public function test_the_refusal_says_how_to_connect_the_account(): void
    {
        $this->expectExceptionMessage('Send me a direct message to get a link');

        $this->inThread('slack', 'U999', fn () => app(ActingUser::class)->resolve());
    }

    /**
     * @return array<string, array{string, ConverseUser}>
     */
    public static function nonPeople(): array
    {
        return [
            'slack bot' => ['slack', new ConverseUser('B0123', isBot: true)],
            'slack self' => ['slack', new ConverseUser('U0123', isSelf: true)],
            'cp bot' => ['cp', new ConverseUser('editor-2', isBot: true)],
            'cp self' => ['cp', new ConverseUser('editor-2', isSelf: true)],
        ];
    }

    #[DataProvider('nonPeople')]
    public function test_a_bot_or_the_bot_itself_never_acts_even_when_linked(string $connection, ConverseUser $chatUser): void
    {
        $this->staff('editor-2', ['access cp'], super: true);
        $this->link('slack', $chatUser->id(), 'editor-2');
        $channel = $connection === 'cp' ? 'Statamic\\Auth\\File\\User:editor-2' : 'D0123';
        $thread = new Thread($connection, $channel, 'test-thread', $chatUser, directMessage: true);

        $this->expectException(CannotActException::class);
        $this->expectExceptionMessage('No one is signed in');

        app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve());
    }

    public function test_an_account_linked_to_a_missing_statamic_user_is_refused(): void
    {
        $this->link('slack', 'U0123', 'deleted-user');

        $this->expectException(CannotActException::class);
        $this->expectExceptionMessage('linked, but not to a Statamic user');

        $this->inThread('slack', 'U0123', fn () => app(ActingUser::class)->resolve());
    }

    public function test_a_web_owner_that_is_the_apps_eloquent_user_model_acts_as_that_user(): void
    {
        config(['auth.providers.users.model' => LinkedAccount::class]);
        $this->staff('42', ['access cp']);

        $byClass = app(ThreadContext::class)->for(
            new Thread('cp', LinkedAccount::class.':42', 'test-thread', directMessage: true),
            fn () => app(ActingUser::class)->resolve(),
        );

        Relation::morphMap(['user' => LinkedAccount::class]);

        try {
            $byAlias = app(ThreadContext::class)->for(
                new Thread('cp', 'user:42', 'test-thread', directMessage: true),
                fn () => app(ActingUser::class)->resolve(),
            );
        } finally {
            Relation::morphMap([], merge: false);
        }

        $this->assertSame('42', $byClass->id());
        $this->assertSame('42', $byAlias->id());
    }
}
