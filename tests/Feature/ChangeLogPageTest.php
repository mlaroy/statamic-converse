<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Inertia\Testing\AssertableInertia;
use Laravel\Converse\Facades\Converse;
use Statamic\Auth\Permissions;
use Statamic\Facades\Permission;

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

    public function test_it_needs_the_assistant_permission_and_its_own(): void
    {
        $this->get(cp_route('converse.changes'))->assertRedirect();

        $assistantOnly = $this->staff('assistant-only', ['access cp', 'use converse assistant']);
        $changesOnly = $this->staff('changes-only', ['access cp', 'view converse changes']);
        $both = $this->staff('both', ['access cp', 'use converse assistant', 'view converse changes']);

        $this->actingAs($assistantOnly)->get(cp_route('converse.changes'))->assertForbidden();
        $this->actingAs($changesOnly)->get(cp_route('converse.changes'))->assertForbidden();
        $this->actingAs($both)->get(cp_route('converse.changes'))->assertOk();
    }

    public function test_the_permission_is_registered(): void
    {
        app(Permissions::class)->boot();

        $this->assertNotNull(Permission::get('view converse changes'));
    }

    public function test_the_assistant_page_links_to_it_for_people_who_can_see_it(): void
    {
        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
        $both = $this->staff('both', ['access cp', 'use converse assistant', 'view converse changes']);
        $assistantOnly = $this->staff('assistant-only', ['access cp', 'use converse assistant']);

        $this->actingAs($both)->get(cp_route('converse.assistant'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('changesUrl', cp_route('converse.changes')));
        $this->actingAs($assistantOnly)->get(cp_route('converse.assistant'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('changesUrl', null));
    }
}
