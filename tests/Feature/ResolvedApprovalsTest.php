<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ResolvedApprovals;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Thread;

/**
 * An answered approval leaves a short "Approved: …" line in the chat,
 * and it's still there after a reload.
 */
class ResolvedApprovalsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
    }

    private function chat($user, bool $approve): array
    {
        TestAgent::fake([new ToolCall('call-1', 'publish_entries', ['entries' => ['about']]), 'Done.']);
        $chat = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat'];
        $thread = $chat['threadId'];

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $thread,
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Publish about']]]],
        ])->assertSuccessful();

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $thread,
            'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => $approve]]],
        ])->assertSuccessful();

        Inertia::flushShared();

        return $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['resolvedApprovals'];
    }

    public function test_an_approved_card_is_remembered_after_a_reload(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('super', super: true);

        $resolved = $this->chat($user, approve: true);

        $this->assertSame('Publish 1 entry on the live website', $resolved['call-1']['reason']);
        $this->assertNotNull($resolved['call-1']['at']);
    }

    public function test_a_rejected_card_is_remembered_too(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('super', super: true);

        $this->assertSame('Publish 1 entry on the live website', $this->chat($user, approve: false)['call-1']['reason']);
    }

    public function test_another_persons_thread_is_never_read(): void
    {
        $this->entry('pages', 'about', published: false);
        $owner = $this->staff('owner', super: true);
        $this->chat($owner, approve: true);
        $thread = Thread::query()->sole();
        $threadId = substr($thread->external_id, strrpos($thread->external_id, ':') + 1);

        $someoneElse = $this->staff('someone-else', super: true);

        $this->assertSame([], ResolvedApprovals::for($threadId, 'cp', 'test-bot', $someoneElse));
        $this->assertNotSame([], ResolvedApprovals::for($threadId, 'cp', 'test-bot', $owner));
    }

    public function test_a_new_chat_has_none(): void
    {
        $this->actingAs($this->staff('super', super: true))->get(cp_route('converse.assistant'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('resolvedApprovals', []));
    }

    public function test_the_chat_shows_a_line_where_the_card_was(): void
    {
        $message = File::get(__DIR__.'/../../resources/js/components/converse/ChatMessage.vue');
        $line = File::get(__DIR__.'/../../resources/js/components/converse/ResolvedApproval.vue');

        // Right after the tool call's chip, inside the same loop, before the text that follows.
        $this->assertMatchesRegularExpression('/<template v-for="\(group, index\) in groups"[^>]*>\s*<MessagePart[\s\S]*?\/>\s*<!--[^>]*-->\s*<ResolvedApproval\s+v-for="item in answeredIn\(group\.parts\)"[\s\S]*?<\/template>/', $message);
        $this->assertSame(1, substr_count($message, '<ResolvedApproval'));
        $this->assertStringContainsString("inject<Record<string, Resolved>>('converseResolvedApprovals'", $message);
        $this->assertStringContainsString("{{ approved ? 'Approved' : 'Rejected' }}:", $line);
        $this->assertStringContainsString(':title="title"', $line);
        $this->assertStringContainsString('not-dark:bg-green-50 dark:border-green-400/20 dark:bg-green-400/10', $line);
    }
}
