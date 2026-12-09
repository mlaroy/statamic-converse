<?php

namespace Cascadia\StatamicConverse\Support;

use Laravel\Converse\ConverseManager;
use Laravel\Converse\Models\ThreadEvent;
use Throwable;

/**
 * The approval cards already answered in a control panel chat, so the
 * transcript can keep a short "Approved: …" line where each card was,
 * even after a reload. Converse keeps each card's text in the run's
 * interrupt event; the tool's result event says when it was answered.
 */
class ResolvedApprovals
{
    /** How far back to look, in events. */
    public const EVENTS = 2000;

    /**
     * @return array<string, array{reason: string, at: ?string}> Keyed by tool call id.
     */
    public static function for(?string $threadId, string $connection, string $bot): array
    {
        if (! $threadId) {
            return [];
        }

        try {
            $thread = ConverseManager::threadModel()::query()
                ->where('connection', $connection)
                ->where('bot', $bot)
                ->where('external_id', 'like', '%:'.str_replace(['%', '_'], ['\%', '\_'], $threadId))
                ->first();

            if (! $thread) {
                return [];
            }

            $events = ThreadEvent::query()
                ->where('thread_id', $thread->getKey())
                ->orderByDesc('id')
                ->limit(self::EVENTS)
                ->get(['payload', 'created_at'])
                ->reverse();
        } catch (Throwable) {
            return [];
        }

        $reasons = [];
        $answered = [];

        foreach ($events as $event) {
            $payload = is_array($event->payload) ? $event->payload : (array) json_decode((string) $event->payload, true);

            if (($payload['type'] ?? null) === 'RUN_FINISHED' && ($payload['outcome']['type'] ?? null) === 'interrupt') {
                foreach ((array) ($payload['outcome']['interrupts'] ?? []) as $interrupt) {
                    $id = (string) ($interrupt['toolCallId'] ?? $interrupt['id'] ?? '');

                    if ($id !== '' && ($interrupt['metadata']['kind'] ?? 'approval') === 'approval') {
                        $reasons[$id] = static::firstLine((string) ($interrupt['message'] ?? ''));
                    }
                }
            }

            if (($payload['type'] ?? null) === 'TOOL_CALL_RESULT' && isset($payload['toolCallId'])) {
                $answered[(string) $payload['toolCallId']] = $event->created_at?->toIso8601String();
            }
        }

        return collect($reasons)
            ->filter(fn ($reason, $id) => array_key_exists($id, $answered))
            ->map(fn ($reason, $id) => ['reason' => $reason, 'at' => $answered[$id]])
            ->all();
    }

    protected static function firstLine(string $text): string
    {
        $line = trim(strtok($text, "\n") ?: '');

        return rtrim($line, ':');
    }
}
