<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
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
 * - On the add-on's CP connection (statamic-converse.connection) and the
 *   terminal it's the signed-in application user (or converse:chat --user).
 *   The web driver doesn't put the user on the thread: it keeps them in the
 *   thread's channel id ("owner"), which the server builds as
 *   "<participant type>:<key>" from the signed-in user (WebDriver::owner()),
 *   never from anything the browser sends. The type must be a Statamic user
 *   (or the app's user model). Guests are "session:<id>" and are refused.
 *   Other web connections are not trusted.
 * - On chat apps (Slack, Telegram, Teams...) the chat user is a platform
 *   account. It resolves through Converse's linked accounts to an application
 *   user, then to its Statamic user. Only in direct messages, unless
 *   statamic-converse.channels is on.
 * - Turns nobody asked for (schedules, $thread->prompt()) have an anonymous
 *   user and never act for anyone.
 */
class ActingUser
{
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

        // A card answered with a chat app button resumes on a thread with no
        // user; act for the person who asked (see ApprovalAskers).
        if ($thread && ($asker = ApprovalAskers::resumed($thread))) {
            $thread = $asker;
        }

        if ($refusal = $this->refusal($thread)) {
            throw new CannotActException($refusal);
        }

        if ($this->isAppUserConnection($thread)) {
            $id = $this->appUserId($thread)
                ?? throw new CannotActException("I can't tell who is asking, so I can't act for them. Sign in to the control panel and ask there.");

            return User::find($id)
                ?? throw new CannotActException('Only Statamic users can do this. Sign in to the control panel and ask there.');
        }

        return $this->fromLinkedAccount($thread);
    }

    /**
     * Why this turn can't act for anyone, before looking anyone up: no chat,
     * nobody asked (a schedule or prompt), or a shared channel. Null when it
     * might. Write tools aren't offered at all when this isn't null.
     */
    public function refusal(?Thread $thread): ?string
    {
        if (! $thread) {
            return 'This only works inside a chat, as a signed-in Statamic user.';
        }

        if ($thread->user() === null && ! $this->isAppUserConnection($thread)) {
            if ($asker = ApprovalAskers::resumed($thread)) {
                $thread = $asker;
            } elseif (ApprovalAskers::pending($thread)) {
                // A button answering a card shown here: the tools stay
                // listed so the run can resume. Acting still needs the
                // asker, found when the card's approval is checked.
                return null;
            }
        }

        $chatUser = $thread->user();

        if ($chatUser && ($chatUser->isAnonymous() || $chatUser->isBot() || $chatUser->isSelf())) {
            return "No one is signed in for this turn (it wasn't started by a person), so I can't act for anyone or change anything.";
        }

        if ($this->isAppUserConnection($thread)) {
            return null;
        }

        if (! $chatUser) {
            return "I can't tell who is asking, so I can't act for them. Sign in to the control panel and ask there.";
        }

        if (! config('statamic-converse.channels') && ! $thread->isDirectMessage()) {
            return 'I only work in direct messages, so other people in this channel can\'t act through your account. Send me a direct message instead.';
        }

        return null;
    }

    /**
     * The CP chat's own connection, or the terminal: connections whose
     * thread belongs to a signed-in application user.
     */
    public function isAppUserConnection(Thread $thread): bool
    {
        if ($thread->connection() === 'terminal' || $this->driver($thread) === 'terminal') {
            return true;
        }

        $cp = config('statamic-converse.connection');

        return filled($cp) && $thread->connection() === $cp;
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
     * The application user id on the CP connection and terminal: the thread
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

        return $key !== '' && $this->isUserType($type) ? $key : null;
    }

    /**
     * Whether a web owner's participant type is a Statamic user: a class
     * that implements Statamic's user contract, or the app's user model
     * (by class or morph alias). Anything else ("session", other models) isn't.
     */
    protected function isUserType(string $type): bool
    {
        if ($type === '' || $type === 'session') {
            return false;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class)) {
            return false;
        }

        if (is_a($class, StatamicUser::class, true)) {
            return true;
        }

        $guard = config('statamic.users.guards.cp', 'web');
        $provider = config("auth.guards.{$guard}.provider", 'users');
        $model = config("auth.providers.{$provider}.model") ?? config('auth.providers.users.model');

        return is_string($model) && $model !== '' && is_a($class, $model, true);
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
        return "Your {$connection} account isn't connected to a Statamic user yet, so I can't act for you here. Send me a direct message to get a link that connects it, or make this change in the control panel.";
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
