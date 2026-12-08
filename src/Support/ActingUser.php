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
 * - On "web" and "terminal" connections it's the signed-in application user
 *   (or converse:chat --user). The web driver doesn't put the user on the
 *   thread: it keeps them in the thread's channel id ("owner"), which the
 *   server builds as "<participant type>:<key>" from the signed-in user
 *   (WebDriver::owner()), never from anything the browser sends. Guests are
 *   "session:<id>" and are refused.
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

        if (in_array($this->driver($thread), self::APP_USER_DRIVERS, true)) {
            $id = $this->appUserId($thread)
                ?? throw new CannotActException("I can't tell who is asking, so I can't act for them. Sign in to the control panel and ask there.");

            return User::find($id)
                ?? throw new CannotActException('Only Statamic users can do this. Sign in to the control panel and ask there.');
        }

        $chatUser = $thread->user();

        if (! $chatUser || $chatUser->isAnonymous() || $chatUser->isBot()) {
            throw new CannotActException("I can't tell who is asking, so I can't act for them. Sign in to the control panel and ask there.");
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

    /**
     * The application user id on web and terminal connections: the thread
     * user when the driver sets one (terminal), the driver's participant, or
     * the key in the web thread's owner ("<type>:<key>", never "session:...").
     */
    protected function appUserId(Thread $thread): ?string
    {
        $chatUser = $thread->user();

        if ($chatUser && ! $chatUser->isAnonymous() && ! $chatUser->isBot() && $chatUser->id() !== '') {
            return $chatUser->id();
        }

        try {
            $driver = $thread->driver();
        } catch (Throwable) {
            $driver = null;
        }

        if ($driver && method_exists($driver, 'participant') && ($participant = $driver->participant())) {
            return (string) (User::fromUser($participant)?->id() ?? '') ?: null;
        }

        [$type, $key] = array_pad(explode(':', (string) $thread->channel()->id(), 2), 2, '');

        return $type !== '' && $type !== 'session' && $key !== '' ? $key : null;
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
