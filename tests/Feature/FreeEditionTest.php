<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request;
use Statamic\Auth\Permissions;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;

/**
 * A site that never chose an edition gets exactly what 0.1.2 did: no change
 * record (no table, no page, no permission).
 */
class FreeEditionTest extends TestCase
{
    use RunsChats;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChats();
    }

    public function test_there_is_no_change_record_table(): void
    {
        $this->assertFalse(Schema::hasTable('statamic_converse_changes'));
    }

    public function test_approved_changes_work_and_nothing_is_recorded(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->staff('super', super: true);
        $this->modelCalls('publish_entries', ['entries' => ['about']]);
        DB::enableQueryLog();

        $thread = $this->terminal('Publish about', 'super');
        $this->terminal('yes', 'super', $thread);

        $this->assertTrue(Entry::find('pages-about')->published());
        $this->assertEmpty(collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'statamic_converse_changes')));
    }

    public function test_there_is_no_change_log_page_link_or_permission(): void
    {
        $user = $this->staff('super', super: true);
        app(Permissions::class)->boot();

        $this->actingAs($user)->get(cp_route('converse.changes'))->assertNotFound();
        $this->actingAs($user)->get(cp_route('converse.assistant'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('changesUrl', null));
        $this->assertNull(Permission::get('view converse changes'));
    }

    public function test_pro_tools_listed_by_hand_dont_run_on_free(): void
    {
        config(['statamic-converse.tools' => [UpdateEntry::class]]);
        $this->entry('pages', 'about');
        $super = $this->staff('super', super: true);

        $this->assertNotContains(UpdateEntry::class, app(ToolRegistry::class)->classes());

        $request = new Request(['entry' => 'about', 'fields' => [['handle' => 'title', 'value' => 'New']]], 'call-free');
        $approval = $this->as($super, fn () => (new UpdateEntry)->shouldRequestApproval($request));
        $result = json_decode($this->as($super, fn () => (new UpdateEntry)->handle($request)), true);

        $this->assertNull($approval);
        $this->assertStringContainsString('part of Converse Pro', $result['error']);
        $this->assertSame('About', Entry::find('pages-about')->get('title'));
    }
}
