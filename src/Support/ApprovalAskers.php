<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Facades\Cache;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Throwable;

/**
 * Who asked for each approval card in a chat app, so answering it works.
 *
 * When someone clicks Approve or Reject in Slack (and other chat apps), the
 * click arrives as a button action, and Converse resumes the run on a
 * thread built from the button alone: it has no user and isn't marked as a
 * direct message. Converse has already checked that the person clicking is
 * the person who asked, but without them on the thread the add-on couldn't
 * tell who to act for, so the write tool went missing and the card stayed
 * pending.
 *
 * So when a card is shown (the person's own message, with the real user and
 * the direct message flag), the asker is remembered for that tool call. On
 * the resume, the tool's approval check finds them again, and the acting
 * user and the direct message rule are worked out from that thread.
 */
class ApprovalAskers
{
    /** @var array<string, Thread> Threads being resumed in this process, by connection and channel. */
    protected static array $resumed = [];

    public static function remember(Thread $thread, ?string $toolCallId): void
    {
        if (! $toolCallId || ! $thread->user() || $thread->user()->isAnonymous()) {
            return;
        }

        $ttl = now()->addSeconds(max(60, (int) config('converse.turns.approval_ttl', 3600)) + 600);
        $user = $thread->user();

        try {
            Cache::put(static::entryKey($thread, $toolCallId), [
                'user' => $user->id(),
                'name' => $user->name(),
                'direct_message' => $thread->isDirectMessage(),
                'thread' => $thread->id(),
                'bot' => $thread->bot(),
            ], $ttl);
            Cache::put(static::channelKey($thread), true, $ttl);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * On a resume (a thread with no user), the asker's thread for this tool
     * call, remembered for the rest of this process's work on the thread.
     */
    public static function resume(Thread $thread, ?string $toolCallId): ?Thread
    {
        if (! $toolCallId || $thread->user() !== null) {
            return null;
        }

        $entry = rescue(fn () => Cache::get(static::entryKey($thread, $toolCallId)), null, report: false);

        if (! is_array($entry) || ! is_string($entry['user'] ?? null)) {
            return null;
        }

        return static::$resumed[static::key($thread)] = new Thread(
            $thread->connection(),
            static::channelId($thread),
            $thread->id() ?? ($entry['thread'] ?? null),
            new User($entry['user'], $entry['name'] ?? null),
            (bool) ($entry['direct_message'] ?? false),
            $thread->bot() ?? ($entry['bot'] ?? null),
        );
    }

    /**
     * The asker's thread when this thread (no user) is being resumed.
     */
    public static function resumed(Thread $thread): ?Thread
    {
        return $thread->user() === null ? (static::$resumed[static::key($thread)] ?? null) : null;
    }

    /**
     * Whether a card shown in this channel may still be answered.
     */
    public static function pending(Thread $thread): bool
    {
        return (bool) rescue(fn () => Cache::get(static::channelKey($thread)), false, report: false);
    }

    public static function reset(): void
    {
        static::$resumed = [];
    }

    protected static function key(Thread $thread): string
    {
        return $thread->connection().':'.static::channelId($thread);
    }

    protected static function channelId(Thread $thread): string
    {
        return $thread->channel()->id();
    }

    protected static function entryKey(Thread $thread, string $toolCallId): string
    {
        return 'statamic-converse:asker:'.sha1(static::key($thread).'|'.$toolCallId);
    }

    protected static function channelKey(Thread $thread): string
    {
        return 'statamic-converse:askers:'.sha1(static::key($thread));
    }
}
