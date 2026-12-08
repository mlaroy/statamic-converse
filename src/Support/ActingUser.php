<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Database\Eloquent\Model;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;
use Throwable;

/**
 * Works out which Statamic user is behind the current conversation turn.
 *
 * - On "web" and "terminal" connections the thread user is the signed-in
 *   application user (or converse:chat --user), so its id is the Statamic id.
 * - On every other connection (Slack, Telegram, Teams...) the chat user is a
 *   platform account. It resolves through Converse's linked accounts to an
 *   application (Eloquent) user, then to its Statamic user.
 */
class ActingUser
{
    /**
     * Drivers whose thread user is an application user.
     *
     * @var list<string>
     */
    public const APP_USER_DRIVERS = ['web', 'terminal'];

    public function __construct(
        protected ThreadContext $context,
        protected ConverseManager $connections,
        protected AccountLinker $linker,
    ) {}

    /**
     * @throws CannotActException
     */
    public function resolve(): StatamicUser
    {
        $thread = $this->context->thread();

        if (! $thread) {
            throw new CannotActException('This only works inside a chat, as a signed-in Statamic user.');
        }

        $chatUser = $thread->user();

        if (! $chatUser || $chatUser->isAnonymous() || $chatUser->isBot()) {
            throw new CannotActException("I can't tell who is asking, so I can't act for them. Sign in to the control panel and ask there.");
        }

        if (in_array($this->driver($thread), self::APP_USER_DRIVERS, true)) {
            return User::find($chatUser->id())
                ?? throw new CannotActException('Only Statamic users can do this. Sign in to the control panel and ask there.');
        }

        return $this->fromLinkedAccount($thread);
    }

    /**
     * The acting user, or null when there isn't one.
     */
    public function find(): ?StatamicUser
    {
        try {
            return $this->resolve();
        } catch (CannotActException) {
            return null;
        }
    }

    protected function fromLinkedAccount(Thread $thread): StatamicUser
    {
        $connection = $thread->connection();

        try {
            $account = $this->linker->account($connection, $thread->user());
        } catch (Throwable $e) {
            report($e);

            $account = null;
        }

        if (! $account instanceof Model) {
            throw new CannotActException($this->unlinkedReason($connection));
        }

        $user = method_exists($account, 'toStatamicUser') ? $account->toStatamicUser() : User::fromUser($account);

        if (! $user instanceof StatamicUser) {
            throw new CannotActException("Your {$connection} account is linked, but not to a Statamic user, so I can't act for you here. Make this change in the control panel.");
        }

        return $user;
    }

    protected function unlinkedReason(string $connection): string
    {
        if (config('statamic.users.repository') === 'file') {
            return "This site keeps its Statamic users in files, so {$connection} accounts can't be linked to them. Make this change in the control panel.";
        }

        return "Your {$connection} account isn't linked to a Statamic user yet, so I can't act for you here. Link it first, or make this change in the control panel.";
    }

    protected function driver(Thread $thread): ?string
    {
        try {
            return $this->connections->getInstanceConfig($thread->connection())['driver'] ?? null;
        } catch (ConverseException) {
            return null;
        }
    }
}
