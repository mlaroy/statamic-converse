<?php

namespace Cascadia\StatamicConverse\Tests\Concerns;

use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Converse\Facades\Converse;
use Statamic\Contracts\Auth\User as StatamicUser;

/**
 * Whole conversations with a faked model: it asks for a tool call, the
 * approval card goes out, and a person answers. No AI provider is called.
 */
trait RunsChats
{
    protected function setUpChats(): void
    {
        // converse:chat --user looks users up through the auth provider.
        config(['auth.providers.users' => ['driver' => 'statamic'], 'statamic-converse.bot' => 'test-bot']);
        Converse::agent('test-bot', TestAgent::class)->connections(['cp', 'terminal']);
        app(ToolRegistry::class)->register(RenameEntry::class);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function modelCalls(string $tool, array $arguments, string $id = 'call-1'): void
    {
        TestAgent::fake([new ToolCall($id, $tool, $arguments), 'Done.']);
    }

    /**
     * One message in the terminal as this Statamic user. Answer an approval
     * by saying "yes" or "no" in the same thread.
     */
    protected function terminal(string $message, string $user, ?string $thread = null): string
    {
        $thread ??= (string) Str::uuid();

        $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => $message, '--thread' => $thread, '--user' => $user])->run();

        return $thread;
    }

    /**
     * Ask in the CP chat, then approve or reject the card.
     */
    protected function inTheControlPanel(StatamicUser $user, string $message, bool $approve, string $callId = 'call-1'): void
    {
        $chat = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat'];
        $thread = $chat['threadId'] ?? $chat['thread']['id'] ?? null;

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $thread,
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $message]]]],
        ])->assertSuccessful();

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $thread,
            'resume' => [['interruptId' => $callId, 'status' => 'resolved', 'payload' => ['approved' => $approve]]],
        ])->assertSuccessful();
    }
}
