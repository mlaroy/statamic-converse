<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Entry;

/**
 * What runs is what was approved: the card's plan is remembered per tool
 * call and checked again when it runs.
 */
class ApprovedPlanTest extends TestCase
{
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
}
