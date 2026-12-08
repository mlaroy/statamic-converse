<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Converse\Accounts\AccountLinker;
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

    #[DataProvider('chatApps')]
    public function test_a_linked_chat_account_acts_as_its_statamic_user(string $connection, string $chatId): void
    {
        $this->staff('editor-2', ['access cp']);
        Schema::create('test_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('statamic_id');
            $table->timestamps();
        });
        $account = LinkedAccount::create(['statamic_id' => 'editor-2']);

        app(AccountLinker::class)->link($connection, new ConverseUser($chatId), $account);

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
            $this->assertStringContainsString('users in files', $e->getMessage());
        }
    }

    public function test_with_database_users_the_refusal_says_to_link_the_account(): void
    {
        config(['statamic.users.repository' => 'eloquent']);

        $this->expectExceptionMessage("isn't linked to a Statamic user yet");

        $this->inThread('slack', 'U999', fn () => app(ActingUser::class)->resolve());
    }
}
