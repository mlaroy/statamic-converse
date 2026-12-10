<?php

namespace Cascadia\StatamicConverse\Tests\Concerns;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Statamic\Contracts\Auth\User as StatamicUser;

/**
 * The control panel chat, driven over HTTP the way the browser does it:
 * a message, then an answer to its approval card. The bot is the one
 * statamic-converse.bot names; fake its model before asking.
 */
trait ChatsInTheControlPanel
{
    /**
     * Send a message in the control panel chat. Returns the thread id.
     */
    protected function ask(StatamicUser $user, string $message): string
    {
        $thread = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat']['threadId'];

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post($this->chatUrl(), [
            'threadId' => $thread,
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $message]]]],
        ])->assertSuccessful();

        return $thread;
    }

    /**
     * Approve or reject the card for this tool call.
     */
    protected function answer(StatamicUser $user, string $thread, bool $approve, string $callId = 'call-1'): void
    {
        Inertia::flushShared();

        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post($this->chatUrl(), [
            'threadId' => $thread,
            'resume' => [['interruptId' => $callId, 'status' => 'resolved', 'payload' => ['approved' => $approve]]],
        ])->assertSuccessful();

        Inertia::flushShared();
    }

    /**
     * What the person saw on approval cards in this chat.
     *
     * @return array<int, string>
     */
    protected function cards(): array
    {
        return $this->chatEvents('RUN_FINISHED')
            ->flatMap(fn (array $event) => $event['outcome']['interrupts'] ?? [])
            ->pluck('message')
            ->all();
    }

    /**
     * What the tool told the model.
     *
     * @return array<string, mixed>
     */
    protected function toolResult(): array
    {
        return json_decode($this->chatEvents('TOOL_CALL_RESULT')->sole()['content'], true);
    }

    protected function chatEvents(string $type): Collection
    {
        return DB::table('converse_thread_events')->orderBy('sequence')->pluck('payload')
            ->map(fn (string $payload) => json_decode($payload, true))
            ->where('type', $type)
            ->values();
    }

    private function chatUrl(): string
    {
        return '/converse/'.config('statamic-converse.bot').'/cp';
    }
}
