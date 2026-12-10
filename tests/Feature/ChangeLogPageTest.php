<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Inertia\Testing\AssertableInertia;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\GlobalSet;

/**
 * Pro: CP > Tools > Assistant > Change log.
 */
class ChangeLogPageTest extends TestCase
{
    protected ?string $edition = 'pro';

    private function record(array $attributes): ChangeRecord
    {
        return ChangeRecord::query()->create([
            'tool' => 'publish_entries',
            'channel' => 'cp',
            'outcome' => 'approved',
            'requested_by' => 'editor',
            'requested_by_name' => 'Edie Editor',
            'decided_by' => 'editor',
            'decided_by_name' => 'Edie Editor',
            'decided_at' => now(),
            'summary' => 'Publish 1 entry on the live website:',
            'arguments' => ['entries' => ['about']],
            'entries' => [],
            ...$attributes,
        ]);
    }

    private function viewer()
    {
        return $this->staff('admin', super: true);
    }

    private function page(array $query = [])
    {
        return $this->actingAs($this->viewer())->get(cp_route('converse.changes', $query))->assertOk();
    }

    public function test_records_are_listed_newest_first(): void
    {
        $this->record(['tool' => 'publish_entries']);
        $this->record(['tool' => 'unpublish_entries']);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('statamic-converse::ChangeLog', false)
            ->has('records', 2)
            ->where('records.0.tool', 'Unpublish Entries')
            ->where('records.1.tool', 'Publish Entries')
            ->where('records.0.channel', 'Control panel')
            ->where('records.0.requestedBy', 'Edie Editor'));
    }

    public function test_it_shows_what_changed_on_each_entry(): void
    {
        $this->entry('pages', 'about');
        $this->record(['entries' => [[
            'id' => 'pages-about', 'title' => 'About', 'collection' => 'pages', 'site' => 'default',
            'before' => ['published' => false, 'title' => 'Old'], 'after' => ['published' => true, 'title' => 'About'], 'saved_as' => 'saved',
        ]]]);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('records.0.planned', false)
            ->where('records.0.entries.0.title', 'About')
            ->where('records.0.entries.0.editUrl', fn ($url) => str_contains($url, 'pages-about'))
            ->where('records.0.entries.0.changes', [
                ['field' => 'published', 'before' => 'draft', 'after' => 'published'],
                ['field' => 'title', 'before' => 'Old', 'after' => 'About'],
            ]));
    }

    public function test_it_filters_by_user_channel_and_outcome(): void
    {
        $this->record(['requested_by' => 'a', 'requested_by_name' => 'Ann', 'decided_by' => 'a', 'decided_by_name' => 'Ann', 'channel' => 'cp']);
        $this->record(['requested_by' => 'b', 'requested_by_name' => 'Bo', 'decided_by' => 'b', 'decided_by_name' => 'Bo', 'channel' => 'slack']);
        $this->record(['requested_by' => 'b', 'requested_by_name' => 'Bo', 'decided_by' => 'b', 'decided_by_name' => 'Bo', 'channel' => 'slack', 'outcome' => 'rejected']);

        $this->page(['user' => 'a'])->assertInertia(fn (AssertableInertia $page) => $page->has('records', 1)->where('filters.user', 'a'));
        $this->page(['channel' => 'slack'])->assertInertia(fn (AssertableInertia $page) => $page->has('records', 2)->where('records.0.channel', 'Slack'));
        $this->page(['outcome' => 'rejected'])->assertInertia(fn (AssertableInertia $page) => $page->has('records', 1)->where('records.0.outcome', 'rejected'));
        $this->page(['user' => 'b', 'outcome' => 'approved'])->assertInertia(fn (AssertableInertia $page) => $page->has('records', 1));

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('userOptions', [['value' => 'a', 'label' => 'Ann'], ['value' => 'b', 'label' => 'Bo']])
            ->where('channelOptions', [['value' => 'cp', 'label' => 'Control panel'], ['value' => 'slack', 'label' => 'Slack']]));
    }

    public function test_an_unanswered_request_shows_as_not_answered_once_it_expires(): void
    {
        config(['converse.turns.approval_ttl' => 3600]);
        $this->record(['outcome' => 'pending', 'decided_by' => null, 'decided_at' => null]);
        $this->travel(2)->hours();
        $this->record(['outcome' => 'pending', 'decided_by' => null, 'decided_at' => null]);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('records.0.outcome', 'pending')
            ->where('records.0.planned', true)
            ->where('records.1.outcome', 'unanswered'));
    }

    public function test_it_pages_through_older_records(): void
    {
        foreach (range(1, 30) as $i) {
            $this->record([]);
        }

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->has('records', 25)->where('previousUrl', null)->where('nextUrl', fn ($url) => str_contains($url, 'page=2')));
    }

    public function test_it_needs_the_assistant_permission(): void
    {
        $this->get(cp_route('converse.changes'))->assertRedirect();

        $cpOnly = $this->staff('cp-only', ['access cp']);
        $changesOnly = $this->staff('changes-only', ['access cp', 'view converse changes']);

        $this->actingAs($cpOnly)->get(cp_route('converse.changes'))->assertForbidden();
        $this->actingAs($changesOnly)->get(cp_route('converse.changes'))->assertForbidden();
    }

    public function test_editors_see_only_their_own_changes_and_no_person_filter(): void
    {
        $this->record(['requested_by' => 'editor', 'decided_by' => 'editor', 'tool' => 'mine']);
        $this->record(['requested_by' => 'someone', 'decided_by' => 'someone', 'requested_by_name' => 'Someone', 'tool' => 'theirs']);
        $editor = $this->staff('editor', ['access cp', 'use converse assistant']);

        $this->actingAs($editor)->get(cp_route('converse.changes', ['user' => 'someone']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('everyone', false)
                ->where('userOptions', [])
                ->where('filters.user', null)
                ->has('records', 1)
                ->where('records.0.tool', 'Mine'));
    }

    public function test_the_view_permission_shows_everyones_changes(): void
    {
        $this->record(['requested_by' => 'editor', 'decided_by' => 'editor']);
        $this->record(['requested_by' => 'someone', 'decided_by' => 'someone']);
        $both = $this->staff('both', ['access cp', 'use converse assistant', 'view converse changes']);

        $this->actingAs($both)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('everyone', true)->has('records', 2)->has('userOptions', 2));
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('everyone', true)->has('records', 2));
    }

    public function test_the_view_permission_hides_values_for_content_the_viewer_cant_view(): void
    {
        $this->entry('pages', 'about');
        $this->entry('articles', 'news');
        $this->record(['requested_by' => 'someone', 'decided_by' => 'someone', 'summary' => 'Change Secret news: Old → New', 'entries' => [
            ['id' => 'pages-about', 'title' => 'About', 'collection' => 'pages', 'site' => 'default', 'before' => ['title' => 'Old about'], 'after' => ['title' => 'About']],
            ['id' => 'articles-news', 'title' => 'Secret news', 'collection' => 'articles', 'site' => 'default', 'before' => ['title' => 'Old'], 'after' => ['title' => 'New']],
            ['id' => 'globals:settings:default', 'title' => 'Settings', 'collection' => null, 'before' => ['phone' => '1'], 'after' => ['phone' => '2']],
        ]]);
        $viewer = $this->staff('auditor', ['access cp', 'use converse assistant', 'view converse changes', 'view pages entries']);

        $this->actingAs($viewer)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.tool', 'Publish Entries')
                ->where('records.0.requestedBy', 'Edie Editor')
                ->where('records.0.summary', "Part of this change is about content you can't view, so its details are hidden.")
                ->where('records.0.entries.0.title', 'About')
                ->where('records.0.entries.0.changes.0.before', 'Old about')
                ->where('records.0.entries.1.title', "An entry you can't view")
                ->where('records.0.entries.1.hidden', true)
                ->where('records.0.entries.1.changes', [])
                ->where('records.0.entries.2.title', "A global set you can't view")
                ->where('records.0.entries.2.changes', []));
    }

    public function test_deleted_content_shows_only_to_people_who_can_view_its_collection(): void
    {
        $this->record(['requested_by' => 'someone', 'entries' => [
            ['id' => 'pages-gone', 'title' => 'Gone page', 'collection' => 'pages', 'site' => 'default', 'before' => ['published' => false], 'after' => ['published' => true]],
        ]]);
        $pagesViewer = $this->staff('pages-viewer', ['access cp', 'use converse assistant', 'view converse changes', 'view pages entries']);
        $other = $this->staff('other', ['access cp', 'use converse assistant', 'view converse changes']);

        $this->actingAs($pagesViewer)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.entries.0.title', 'Gone page')
                ->where('records.0.entries.0.editUrl', null)
                ->where('records.0.entries.0.changes.0.after', 'published'));
        $this->actingAs($other)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.entries.0.title', "An entry you can't view")
                ->where('records.0.entries.0.changes', []));
    }

    public function test_globals_show_their_values_to_people_who_can_edit_the_set(): void
    {
        $set = GlobalSet::make('settings')->title('Settings');
        $set->save();
        $set->makeLocalization('default')->data(['phone' => '2'])->save();
        $this->record(['tool' => 'update_global_fields', 'requested_by' => 'someone', 'entries' => [
            ['id' => 'globals:settings:default', 'title' => 'Settings', 'collection' => null, 'before' => ['phone' => '1'], 'after' => ['phone' => '2']],
        ]]);
        $globalsEditor = $this->staff('globals-editor', ['access cp', 'use converse assistant', 'view converse changes', 'edit settings globals']);

        $this->actingAs($globalsEditor)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.entries.0.title', 'Settings')
                ->where('records.0.entries.0.hidden', false)
                ->where('records.0.entries.0.changes.0.before', '1')
                ->where('records.0.entries.0.changes.0.after', '2'));
    }

    public function test_an_error_about_content_the_viewer_cant_view_is_hidden_too(): void
    {
        $this->entry('articles', 'news');
        $error = '[news] matches 2 entries (Secret news [articles] id articles-news). Use the entry\'s id instead.';
        $this->record(['requested_by' => 'someone', 'error' => $error, 'entries' => [
            ['id' => 'articles-news', 'title' => 'Secret news', 'collection' => 'articles', 'site' => 'default', 'before' => ['published' => false], 'after' => ['published' => true]],
        ]]);
        $auditor = $this->staff('auditor', ['access cp', 'use converse assistant', 'view converse changes']);

        $response = $this->actingAs($auditor)->get(cp_route('converse.changes'))->assertOk();

        $response->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.error', "The change didn't go through. The details are about content you can't view."));
        $this->assertStringNotContainsString('Secret news', $response->getContent());

        // The person who asked, and anyone who can view it, still see the real error.
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.error', $error));
    }

    public function test_people_see_the_values_of_their_own_changes(): void
    {
        $this->entry('articles', 'news');
        $this->record(['requested_by' => 'editor', 'entries' => [
            ['id' => 'articles-news', 'title' => 'News', 'collection' => 'articles', 'site' => 'default', 'before' => ['title' => 'Old'], 'after' => ['title' => 'News']],
        ]]);
        $editor = $this->staff('editor', ['access cp', 'use converse assistant']);

        $this->actingAs($editor)->get(cp_route('converse.changes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.entries.0.title', 'News')->where('records.0.entries.0.hidden', false));
    }

    public function test_the_assistant_page_links_to_it_for_everyone_who_can_use_the_assistant(): void
    {
        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
        $assistantOnly = $this->staff('assistant-only', ['access cp', 'use converse assistant']);

        $this->actingAs($assistantOnly)->get(cp_route('converse.assistant'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('changesUrl', cp_route('converse.changes')));
    }
}
