<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Support\Edition;
use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ContentTools;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\CreateTerm;
use Cascadia\StatamicConverse\Tools\DescribeCollection;
use Cascadia\StatamicConverse\Tools\ListTerms;
use Cascadia\StatamicConverse\Tools\RenameTerm;
use Cascadia\StatamicConverse\Tools\TagEntries;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Events\TermSaved;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;

/**
 * Pro: create and edit entries, taxonomy terms, and the read tools behind
 * them. Every write goes through the same safety layer as the basic tools.
 */
class ContentToolsTest extends TestCase
{
    use CallsTools;
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function fields(array $values): array
    {
        return collect($values)->map(fn ($value, $handle) => ['handle' => $handle, 'value' => $value])->values()->all();
    }

    // Registration

    public function test_free_sites_get_no_content_tools(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'free']);

        $classes = app(ToolRegistry::class)->classes();

        foreach (ContentTools::TOOLS as $tool) {
            $this->assertNotContains($tool, $classes);
        }
    }

    public function test_pro_sites_get_them_and_can_leave_some_out(): void
    {
        $this->assertEmpty(array_diff(ContentTools::TOOLS, app(ToolRegistry::class)->classes()));

        config(['statamic-converse.pro_tools' => [CreateEntry::class]]);

        $this->assertContains(CreateEntry::class, app(ToolRegistry::class)->classes());
        $this->assertNotContains(TagEntries::class, app(ToolRegistry::class)->classes());
    }

    // describe_collection and list_terms

    public function test_describe_collection_lists_fields_options_and_what_the_assistant_can_set(): void
    {
        $result = $this->tool(DescribeCollection::class, ['collection' => 'Listings']);
        $fields = collect($result['fields'])->keyBy('handle');

        $this->assertSame('listings', $result['handle']);
        $this->assertTrue($result['can_create']);
        $this->assertSame([['handle' => 'tags', 'title' => 'Tags']], $result['taxonomies']);
        $this->assertTrue($fields['price']['required']);
        $this->assertSame('integer', $fields['price']['type']);
        $this->assertSame(['for_sale' => 'For sale', 'sold' => 'Sold'], $fields['status']['options']);
        $this->assertSame('with tag_entries, or as a CSV import column', $fields['tags']['assistant_can_set']);
        $this->assertTrue($fields['summary']['assistant_can_set']);
        $this->assertTrue($fields['body']['assistant_can_set']);
        $this->assertFalse($fields['extras']['assistant_can_set']);
        $this->assertSame(['h2', 'bold', 'italic', 'anchor', 'unorderedlist'], $fields['body']['formatting']);
        $this->assertTrue($fields['story']['has_sets']);
        $this->assertSame(['assets', 'listings', 3], [$fields['photos']['container'], $fields['photos']['folder'], $fields['photos']['max_files']]);
    }

    public function test_describe_collection_only_covers_collections_the_user_can_view(): void
    {
        $result = $this->tool(DescribeCollection::class, ['collection' => 'listings'], $this->staff('pages-only', ['access cp', 'use converse assistant', 'view pages entries']));

        $this->assertStringContainsString("There's no collection [listings]", $result['error']);
    }

    public function test_list_terms_lists_a_taxonomys_terms_and_needs_view_permission(): void
    {
        $result = $this->tool(ListTerms::class, ['taxonomy' => 'tags']);

        $this->assertSame(['downtown', 'waterfront'], collect($result['terms'])->pluck('slug')->all());
        $this->assertSame(['waterfront'], collect($this->tool(ListTerms::class, ['taxonomy' => 'tags', 'query' => 'water'])['terms'])->pluck('slug')->all());
        $this->assertSame([['handle' => 'tags', 'title' => 'Tags']], $this->tool(ListTerms::class, [])['taxonomies']);
        $this->assertArrayHasKey('error', $this->tool(ListTerms::class, ['taxonomy' => 'tags'], $this->staff('no-tags', ['access cp', 'use converse assistant'])));
    }

    // create_entry

    public function test_create_entry_makes_a_draft_with_validated_values_and_a_statamic_slug(): void
    {
        $result = $this->tool(CreateEntry::class, [
            'collection' => 'listings',
            'title' => 'Harbour View Café',
            'fields' => $this->fields(['price' => '525000', 'featured' => 'yes', 'status' => 'for_sale', 'open_house' => '2026-12-20', 'summary' => 'Two beds by the water.']),
        ]);

        $entry = Entry::find($result['created']['id']);

        $this->assertFalse($entry->published());
        $this->assertSame('harbour-view-cafe', $entry->slug());
        $this->assertSame(525000, $entry->get('price'));
        $this->assertTrue($entry->get('featured'));
        $this->assertSame('for_sale', $entry->get('status'));
        // Stored the way the control panel's date field stores it.
        $this->assertStringStartsWith('2026-12-20', $entry->get('open_house'));
        $this->assertSame('lister', $entry->get('updated_by'));
    }

    public function test_create_entry_refuses_values_the_blueprint_rejects(): void
    {
        $missing = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'No price']);
        $notANumber = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Cheap', 'fields' => $this->fields(['price' => 'cheap'])]);
        $badOption = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Gone', 'fields' => $this->fields(['price' => '1', 'status' => 'gone'])]);
        $bard = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Rich', 'fields' => $this->fields(['price' => '1', 'extras' => 'Hello'])]);
        $unknown = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Odd', 'fields' => $this->fields(['price' => '1', 'colour' => 'red'])]);

        $this->assertStringContainsString('Price', $missing['error']);
        $this->assertStringContainsString('required', $missing['error']);
        $this->assertStringContainsString('"Price" needs a whole number', $notANumber['error']);
        $this->assertStringContainsString('doesn\'t have the option "gone". Choose from: For sale, Sold', $badOption['error']);
        $this->assertStringContainsString('is a replicator field', $bard['error']);
        $this->assertStringContainsString('no field "colour"', $unknown['error']);
        $this->assertSame(0, Entry::query()->where('collection', 'listings')->count());
    }

    public function test_create_entry_needs_create_permission_and_a_free_slug(): void
    {
        $this->listing('harbour-view');
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view listings entries', 'edit listings entries']);

        $this->assertStringContainsString("doesn't have permission to create Listings entries", $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'New', 'fields' => $this->fields(['price' => '1'])], $viewer)['error']);
        $this->assertStringContainsString('already an entry with the slug "harbour-view"', $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Harbour View', 'fields' => $this->fields(['price' => '1'])])['error']);
    }

    public function test_create_entry_dates_entries_in_a_dated_collection(): void
    {
        Collection::find('listings')->dated(true)->save();

        $today = Entry::find($this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Today', 'fields' => $this->fields(['price' => '1'])])['created']['id']);
        $given = Entry::find($this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Given', 'fields' => $this->fields(['price' => '1', 'date' => '2026-12-20'])])['created']['id']);

        $this->assertSame(now()->toDateString(), $today->date()->toDateString());
        $this->assertSame('2026-12-20', $given->date()->toDateString());
        $this->assertFalse($given->published());
    }

    public function test_create_entry_appends_to_a_structured_collection(): void
    {
        $this->entry('pages', 'home');
        Collection::find('pages')->structureContents(['max_depth' => 3])->save();
        $user = $this->staff('super', super: true);

        $result = $this->tool(CreateEntry::class, ['collection' => 'pages', 'title' => 'About us'], $user);

        $this->assertContains($result['created']['id'], Collection::find('pages')->structure()->in('default')->flattenedPages()->map->id()->all());
    }

    public function test_the_create_approval_card_shows_the_values_and_that_its_a_draft(): void
    {
        $reason = $this->reason(CreateEntry::class, ['collection' => 'listings', 'title' => 'Harbour View', 'fields' => $this->fields(['price' => '525000'])]);

        $this->assertStringStartsWith('Create a draft entry "Harbour View" in Listings', $reason);
        $this->assertStringContainsString('Price: 525,000', $reason);
        $this->assertStringContainsString('Slug: harbour-view', $reason);
        $this->assertStringContainsString("It won't be on the website until someone publishes it.", $reason);
        $this->assertNull($this->as($this->lister(), fn () => (new CreateEntry)->shouldRequestApproval(new Request(['collection' => 'listings', 'title' => 'No price']))));
    }

    // update_entry_fields

    public function test_update_entry_changes_simple_fields_and_shows_old_and_new(): void
    {
        $this->listing('harbour-view', ['summary' => str_repeat('Lovely ', 30), 'status' => 'for_sale']);

        $reason = $this->reason(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '525000', 'status' => 'sold', 'summary' => 'Short now.'])]);
        $result = $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '525000', 'status' => 'sold', 'summary' => 'Short now.'])]);

        $this->assertStringStartsWith('Change 3 fields on Harbour View [listings]', $reason);
        $this->assertStringContainsString('Price: 100,000 → 525,000', $reason);
        $this->assertStringContainsString('Status: For sale → Sold', $reason);
        $this->assertStringContainsString('Summary: Lovely Lovely', $reason);
        $this->assertStringContainsString('… → Short now.', $reason);
        $this->assertSame(['price', 'status', 'summary'], $result['changed']);
        $entry = Entry::find('listings-harbour-view');
        $this->assertSame(525000, $entry->get('price'));
        $this->assertSame('sold', $entry->get('status'));
        $this->assertSame('lister', $entry->get('updated_by'));
    }

    public function test_update_entry_can_change_the_title_and_slug(): void
    {
        $this->listing('harbour-view');

        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['title' => 'Harbour Vista', 'slug' => 'Harbour Vista'])]);

        $this->assertSame('Harbour Vista', Entry::find('listings-harbour-view')->get('title'));
        $this->assertSame('harbour-vista', Entry::find('listings-harbour-view')->slug());
    }

    public function test_update_entry_refuses_unsupported_fields_bad_values_and_no_permission(): void
    {
        $this->listing('harbour-view');
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view listings entries']);

        $this->assertStringContainsString('is a replicator field', $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['extras' => 'x'])])['error']);
        $this->assertStringContainsString('publish_entries', $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['published' => 'true'])])['error']);
        $this->assertStringContainsString('required', $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => ''])])['error']);
        $this->assertStringContainsString('nothing to change', $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '100000'])])['error']);
        $this->assertStringContainsString("doesn't have permission to edit", $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '1'])], $viewer)['error']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
    }

    /**
     * Fields the control panel doesn't let anyone edit, and the entry's own
     * reserved data, through both write tools.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function fieldsTheAssistantCantSet(): array
    {
        $cases = [];

        foreach (['create_entry' => CreateEntry::class, 'update_entry_fields' => UpdateEntry::class] as $name => $tool) {
            foreach (['author', 'updated_by', 'blueprint', 'parent', 'id'] as $handle) {
                $cases["{$name}: {$handle}"] = [$tool, $handle, "\"{$handle}\" can't be changed by the assistant"];
            }

            foreach (['secret_note' => 'Secret note', 'score' => 'Score', 'reference' => 'Reference'] as $handle => $display) {
                $cases["{$name}: {$handle}"] = [$tool, $handle, "\"{$display}\" can't be edited in the control panel"];
            }
        }

        return $cases;
    }

    #[DataProvider('fieldsTheAssistantCantSet')]
    public function test_hidden_computed_read_only_and_reserved_fields_are_refused(string $tool, string $handle, string $refusal): void
    {
        File::put($this->blueprints.'/collections/listings/listing.yaml', str_replace(
            '{ handle: slug, field: { type: slug, display: Slug } }',
            "{ handle: slug, field: { type: slug, display: Slug } }\n"
            ."          - { handle: secret_note, field: { type: text, display: 'Secret note', visibility: hidden } }\n"
            ."          - { handle: score, field: { type: text, display: Score, visibility: computed } }\n"
            .'          - { handle: reference, field: { type: text, display: Reference, visibility: read_only } }',
            File::get($this->blueprints.'/collections/listings/listing.yaml'),
        ));
        $this->listing('harbour-view', ['secret_note' => 'shh', 'score' => '9', 'reference' => 'R1']);
        $before = Entry::find('listings-harbour-view')->data()->all();
        $value = $handle === 'parent' ? 'listings-harbour-view' : 'changed';
        $arguments = $tool === CreateEntry::class
            ? ['collection' => 'listings', 'title' => 'Garden Suite', 'fields' => [['handle' => 'price', 'value' => '1'], ['handle' => $handle, 'value' => $value]]]
            : ['entry' => 'harbour-view', 'fields' => $this->field($handle, $value)];
        $request = new Request($arguments, 'call-refused');

        $approval = $this->as($this->lister(), fn () => (new $tool)->shouldRequestApproval($request));
        $result = $this->tool($tool, $arguments);

        $this->assertNull($approval);
        $this->assertStringContainsString($refusal, $result['error']);
        $this->assertSame(1, Entry::query()->where('collection', 'listings')->count());
        $this->assertSame($before, Entry::find('listings-harbour-view')->data()->all());
    }

    public function test_update_entry_respects_revisions(): void
    {
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => sys_get_temp_dir().'/statamic-converse-revisions']);
        Collection::find('listings')->revisionsEnabled(true)->save();
        $this->listing('harbour-view');

        $this->assertStringContainsString('uses revisions', $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '1'])])['error']);

        config(['statamic-converse.revisions' => 'working_copy']);
        $result = $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '2'])]);

        $this->assertSame('working_copy', $result['saved_as']);
        $this->assertTrue(Entry::find('listings-harbour-view')->hasWorkingCopy());
    }

    // Terms

    public function test_create_term_adds_a_term_with_permission(): void
    {
        $creator = $this->lister('creator', ['create tags terms']);

        $this->assertSame('Add the term "Mountain View" (slug: mountain-view) to Tags.', $this->reason(CreateTerm::class, ['taxonomy' => 'tags', 'title' => 'Mountain View'], $creator));
        $result = $this->tool(CreateTerm::class, ['taxonomy' => 'tags', 'title' => 'Mountain View'], $creator);

        $this->assertSame('tags::mountain-view', $result['created']['id']);
        $this->assertSame('Mountain View', Term::find('tags::mountain-view')->title());
        $this->assertStringContainsString('already has "Waterfront"', $this->tool(CreateTerm::class, ['taxonomy' => 'tags', 'title' => 'Waterfront'], $creator)['error']);
        $this->assertStringContainsString("doesn't have permission to create Tags terms", $this->tool(CreateTerm::class, ['taxonomy' => 'tags', 'title' => 'Other'])['error']);
    }

    public function test_rename_term_changes_the_title_and_only_changes_the_slug_when_asked(): void
    {
        $editor = $this->lister('term-editor', ['edit tags terms']);

        $this->assertStringContainsString('Waterfront → Oceanfront', $this->reason(RenameTerm::class, ['taxonomy' => 'tags', 'term' => 'waterfront', 'title' => 'Oceanfront'], $editor));
        $this->tool(RenameTerm::class, ['taxonomy' => 'tags', 'term' => 'Waterfront', 'title' => 'Oceanfront'], $editor);
        $this->assertSame('Oceanfront', Term::find('tags::waterfront')->title());

        // Statamic updates entries that use the old slug itself; its listener
        // can't query this test's mocked users, so it's off here.
        app('events')->forget(TermSaved::class);
        $this->tool(RenameTerm::class, ['taxonomy' => 'tags', 'term' => 'waterfront', 'title' => 'Oceanfront', 'slug' => 'oceanfront'], $editor);
        $this->assertNotNull(Term::find('tags::oceanfront'));

        $this->assertStringContainsString("doesn't have permission to edit Tags terms", $this->tool(RenameTerm::class, ['taxonomy' => 'tags', 'term' => 'downtown', 'title' => 'Centre'])['error']);
    }

    public function test_tag_entries_adds_and_removes_terms_as_a_batch(): void
    {
        $this->listing('one');
        $this->listing('two', ['tags' => ['downtown']]);
        $this->listing('three', ['tags' => ['waterfront']]);

        $reason = $this->reason(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['Waterfront'], 'entries' => ['one', 'two', 'three']]);
        $result = $this->tool(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['Waterfront'], 'entries' => ['one', 'two', 'three']]);

        $this->assertStringContainsString("Add Waterfront to 3 entries:\n• One [listings] (adds Waterfront)\n• Two [listings] (adds Waterfront)\n• Three [listings] (already has it)", $reason);
        $this->assertCount(2, $result['tagged']);
        $this->assertSame(['waterfront'], Entry::find('listings-one')->get('tags'));
        $this->assertSame(['downtown', 'waterfront'], Entry::find('listings-two')->get('tags'));

        $this->tool(TagEntries::class, ['action' => 'remove', 'taxonomy' => 'tags', 'terms' => ['waterfront'], 'entries' => ['one', 'two']]);

        $this->assertNull(Entry::find('listings-one')->get('tags'));
        $this->assertSame(['downtown'], Entry::find('listings-two')->get('tags'));
    }

    public function test_tag_entries_is_all_or_nothing_and_refuses_collections_without_the_taxonomy(): void
    {
        $this->listing('one');
        $this->entry('pages', 'about');
        $super = $this->staff('super', super: true);

        $result = $this->tool(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['waterfront'], 'entries' => ['one', 'about']], $super);

        $this->assertStringContainsString("Pages doesn't use Tags", $result['error']);
        $this->assertNull(Entry::find('listings-one')->get('tags'));
        $this->assertStringContainsString('has no term "Beachy"', $this->tool(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['Beachy'], 'entries' => ['one']])['error']);
        $this->assertStringContainsString("can't edit it", $this->tool(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['waterfront'], 'entries' => ['one']], $this->staff('viewer', ['access cp', 'use converse assistant', 'view listings entries', 'view tags terms']))['error']);
    }

    // Change log

    public function test_the_change_log_records_creates_edits_tags_and_term_renames(): void
    {
        $this->setUpChats();
        $this->listing('harbour-view', ['tags' => ['downtown']]);
        $this->lister('lister', ['edit tags terms']);

        $steps = [
            ['create_entry', ['collection' => 'listings', 'title' => 'New Place', 'fields' => $this->fields(['price' => '5'])]],
            ['update_entry_fields', ['entry' => 'harbour-view', 'fields' => $this->fields(['price' => '7'])]],
            ['tag_entries', ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['waterfront'], 'entries' => ['harbour-view']]],
            ['rename_term', ['taxonomy' => 'tags', 'term' => 'downtown', 'title' => 'City Centre']],
        ];

        foreach ($steps as $i => [$tool, $arguments]) {
            $this->modelCalls($tool, $arguments, "call-{$i}");
            $thread = $this->terminal('Go', 'lister');
            $this->terminal('yes', 'lister', $thread);
        }

        $records = ChangeRecord::query()->oldest('id')->get();

        $this->assertSame(['approved', 'approved', 'approved', 'approved'], $records->pluck('outcome')->all());
        $this->assertSame([], $records[0]->entries[0]['before']);
        $this->assertSame('New Place', $records[0]->entries[0]['after']['title']);
        $this->assertSame(['price' => 100000], $records[1]->entries[0]['before']);
        $this->assertSame(['price' => 7], $records[1]->entries[0]['after']);
        $this->assertSame(['tags' => ['downtown']], $records[2]->entries[0]['before']);
        $this->assertSame(['tags' => ['downtown', 'waterfront']], $records[2]->entries[0]['after']);
        $this->assertSame('tags::downtown', $records[3]->entries[0]['id']);
        $this->assertSame(['title' => 'Downtown'], $records[3]->entries[0]['before']);
        $this->assertSame(['title' => 'City Centre'], $records[3]->entries[0]['after']);
    }

    public function test_a_rejected_create_keeps_what_it_would_have_made(): void
    {
        $this->setUpChats();
        $this->lister();
        $this->modelCalls('create_entry', ['collection' => 'listings', 'title' => 'Maybe', 'fields' => $this->fields(['price' => '5'])]);

        $thread = $this->terminal('Go', 'lister');
        $this->terminal('no', 'lister', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame('rejected', $record->outcome);
        $this->assertSame('Maybe', $record->entries[0]['title']);
        $this->assertSame([], $record->entries[0]['before']);
        $this->assertSame(5, $record->entries[0]['after']['price']);
        $this->assertSame(0, Entry::query()->where('collection', 'listings')->count());
    }

    public function test_options_can_be_given_by_label_or_key_in_any_case(): void
    {
        foreach (['Sold' => 'sold', 'for sale' => 'for_sale', 'FOR_SALE' => 'for_sale', 'For Sale' => 'for_sale'] as $input => $stored) {
            $this->listing('harbour-view', ['status' => $stored === 'sold' ? 'for_sale' : 'sold']);

            $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->fields(['status' => $input])]);

            $this->assertSame($stored, Entry::find('listings-harbour-view')->get('status'), $input);
        }
    }

    public function test_the_change_log_page_shows_option_labels_and_term_titles(): void
    {
        $this->listing('harbour-view');
        ChangeRecord::query()->create([
            'tool' => 'update_entry_fields', 'channel' => 'cp', 'outcome' => 'approved',
            'entries' => [[
                'id' => 'listings-harbour-view', 'title' => 'Harbour View', 'collection' => 'listings', 'site' => 'default',
                'before' => ['status' => 'for_sale', 'tags' => null], 'after' => ['status' => 'sold', 'tags' => ['waterfront']], 'saved_as' => 'saved',
            ]],
        ]);

        $this->actingAs($this->staff('admin', super: true))->get(cp_route('converse.changes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.entries.0.changes', [
                ['field' => 'status', 'before' => 'For sale', 'after' => 'Sold'],
                ['field' => 'tags', 'before' => '(empty)', 'after' => 'Waterfront'],
            ]));
    }
}
