<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\ChatsInTheControlPanel;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\Entry;

/**
 * What runs is what was approved: the card's plan is remembered per tool
 * call and checked again when it runs.
 */
class ApprovedPlanTest extends TestCase
{
    use ChatsInTheControlPanel;

    private function super()
    {
        return $this->staff('super', super: true);
    }

    private function publish(Request $request): array
    {
        return json_decode($this->as($this->super(), fn () => (new PublishEntries)->handle($request)), true);
    }

    public function test_an_unchanged_plan_runs(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-same');

        $this->assertNotNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));
        $this->publish($request);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_another_entry_turning_up_with_that_name_refuses_the_run(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-drift');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        $this->entry('articles', 'about', published: false);

        $this->assertArrayHasKey('error', $this->publish($request));
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_an_unrelated_edit_doesnt_stop_an_approved_publish(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-unrelated');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        Entry::find('pages-about')->set('title', 'About us')->save();
        $this->publish($request);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_a_refused_request_gets_no_card_and_never_writes_later(): void
    {
        $request = new Request(['entries' => ['about']], 'call-refused');

        $this->assertNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));

        $this->entry('pages', 'about', published: false);

        $this->assertStringContainsString('would have been refused', $this->publish($request)['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_call_never_shown_for_approval_is_refused(): void
    {
        $this->entry('pages', 'about', published: false);

        $this->assertStringContainsString("There's no record of this change being shown for approval", $this->publish(new Request(['entries' => ['about']], 'call-never'))['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_card_stays_a_card_when_answered_after_things_changed(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-stays');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        Entry::find('pages-about')->delete();

        $this->assertNotNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));
        $this->assertArrayHasKey('error', $this->publish($request));
    }

    /**
     * The whole thing in the control panel chat: the card goes out, the
     * content changes, then the person approves.
     */
    private function publishInTheChat(\Closure $meanwhile): void
    {
        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
        TestAgent::fake([new ToolCall('call-1', 'publish_entries', ['entries' => ['about', 'contact']]), 'Done.']);
        $user = $this->super();

        $thread = $this->ask($user, 'Publish about and contact');
        $this->assertCount(1, $this->cards());
        $meanwhile();
        $this->answer($user, $thread, approve: true);
    }

    public function test_in_the_chat_a_change_after_the_card_stops_the_approved_run(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('pages', 'contact', published: false);

        // Someone publishes one of them before the card is answered.
        $this->publishInTheChat(fn () => Entry::find('pages-contact')->published(true)->save());

        $this->assertStringContainsString('This changed since you approved it', $this->toolResult()['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_in_the_chat_an_unchanged_card_runs_when_approved(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('pages', 'contact', published: false);

        $this->publishInTheChat(fn () => null);

        $this->assertArrayNotHasKey('error', $this->toolResult());
        $this->assertTrue(Entry::find('pages-about')->published());
        $this->assertTrue(Entry::find('pages-contact')->published());
    }
}
