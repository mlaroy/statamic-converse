<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\PreviewCsvImport;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\TagEntries;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Actions\ListAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * Fixes from the 2026-12-09 security review.
 */
class SecurityFixesTest extends TestCase
{
    use HasListings;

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

    private function tool(string $tool, array $arguments, $user = null): array
    {
        return json_decode($this->as($user ?? $this->lister(), fn () => (new $tool)->handle(new Request($arguments))), true);
    }

    private function attachCsv(string $contents): void
    {
        Storage::fake('converse');
        Storage::disk('converse')->put('staged/listings.csv', $contents);
        $attachment = new Attachment(AttachmentType::Document, 'text/csv', 'listings.csv', strlen($contents), 'csv-1', null, 'converse', 'staged/listings.csv');
        $this->mock(ListAttachmentsAction::class, fn ($mock) => $mock->shouldReceive('handle')->andReturn(collect([$attachment])));
    }

    /**
     * A listing in a collection with revisions, with an editor's pending
     * working copy that renames it.
     */
    private function pendingWorkingCopy()
    {
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => sys_get_temp_dir().'/statamic-converse-revisions-'.uniqid(), 'statamic-converse.revisions' => 'working_copy']);
        Collection::find('listings')->revisionsEnabled(true)->save();
        $entry = $this->listing('harbour-view', ['mls' => 'A100']);
        $entry->set('title', 'Harbour View (draft rename)');
        $entry->makeWorkingCopy()->user($this->staff('wc-editor', ['access cp']))->save();

        return Entry::find('listings-harbour-view');
    }

    // M1

    public function test_tagging_keeps_an_editors_pending_working_copy(): void
    {
        $this->pendingWorkingCopy();

        $this->tool(TagEntries::class, ['action' => 'add', 'taxonomy' => 'tags', 'terms' => ['waterfront'], 'entries' => ['harbour-view']]);

        $copy = Entry::find('listings-harbour-view')->workingCopy()->attributes()['data'];
        $this->assertSame('Harbour View (draft rename)', $copy['title']);
        $this->assertSame(['waterfront'], $copy['tags']);
    }

    public function test_a_csv_import_keeps_an_editors_pending_working_copy(): void
    {
        $this->pendingWorkingCopy();
        $this->attachCsv("mls,price\nA100,525000\n");

        $this->tool(ImportCsv::class, ['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'price', 'field' => 'price']], 'match_by' => 'mls']);

        $copy = Entry::find('listings-harbour-view')->workingCopy()->attributes()['data'];
        $this->assertSame('Harbour View (draft rename)', $copy['title']);
        $this->assertSame(525000, $copy['price']);
    }

    // M3

    public function test_a_csv_never_updates_or_names_entries_the_person_cant_view(): void
    {
        $this->entry('pages', 'secret', data: ['title' => 'Secret page']);
        $this->attachCsv("title,body\nSecret page,Hello\n");
        $pagesEditor = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'create pages entries']);
        $listingsOnly = $this->staff('listings-only', ['access cp', 'use converse assistant', 'view listings entries', 'edit listings entries', 'create listings entries']);

        // Someone who can't view pages gets no pages collection at all.
        $this->assertStringContainsString("There's no collection [pages]", json_decode($this->as($listingsOnly, fn () => (new PreviewCsvImport)->handle(new Request(['attachment_id' => 'csv-1', 'collection' => 'pages', 'mapping' => [['column' => 'title', 'field' => 'title']], 'match_by' => 'title']))), true)['error']);

        // Within a collection, an unviewable match is skipped without its name.
        $this->listing('hidden', ['mls' => 'Z9', 'title' => 'Hidden listing']);
        $this->attachCsv("mls,price\nZ9,1\n");
        Gate::before(fn ($user, $ability, $args) => $ability === 'view' && ($args[0] ?? null) instanceof \Statamic\Contracts\Entries\Entry && $args[0]->slug() === 'hidden' ? false : null);

        $preview = json_decode($this->as($this->lister(), fn () => (new PreviewCsvImport)->handle(new Request(['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'price', 'field' => 'price']], 'match_by' => 'mls']))), true);

        $this->assertStringContainsString("it matches an entry you can't view", json_encode($preview));
        $this->assertStringNotContainsString('Hidden listing', json_encode($preview));
        $this->assertSame(1, Entry::query()->where('collection', 'listings')->where('mls', 'Z9')->count());
    }

    public function test_a_slug_conflict_doesnt_name_an_entry_the_person_cant_view(): void
    {
        $this->listing('harbour-view', ['title' => 'Private Harbour']);
        Gate::before(fn ($user, $ability, $args) => $ability === 'view' && ($args[0] ?? null) instanceof \Statamic\Contracts\Entries\Entry ? false : null);

        $result = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Harbour View', 'fields' => [['handle' => 'price', 'value' => '1']]]);

        $this->assertStringContainsString('already an entry with the slug "harbour-view" in Listings.', $result['error']);
        $this->assertStringNotContainsString('Private Harbour', $result['error']);
    }

    // The publish card (from the live harness)

    public function test_publishing_without_permission_gets_no_card_and_says_why(): void
    {
        $this->listing('harbour-view', published: false);

        // All or nothing, so no card at all: the model is told why.
        $approval = $this->as($this->lister(), fn () => (new PublishEntries)->shouldRequestApproval(new Request(['entries' => ['harbour-view']])));
        $result = $this->tool(PublishEntries::class, ['entries' => ['harbour-view']]);

        $this->assertNull($approval);
        $this->assertStringContainsString("lister doesn't have permission to publish", $result['error']);
    }

    // M2: what runs is what was approved

    public function test_a_change_made_after_the_card_is_refused_at_run_time(): void
    {
        $this->listing('harbour-view');
        $request = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-m2');
        $user = $this->lister();

        $this->assertNotNull($this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request)));

        // Someone else edits the entry before the person approves.
        Entry::find('listings-harbour-view')->set('price', 450000)->save();

        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($request)), true);

        $this->assertStringContainsString('This changed since you approved it', $result['error']);
        $this->assertSame(450000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_an_unchanged_plan_runs(): void
    {
        $this->listing('harbour-view');
        $request = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-same');
        $user = $this->lister();

        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request));
        $this->as($user, fn () => (new UpdateEntry)->handle($request));

        $this->assertSame(525000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_a_change_refused_without_a_card_never_writes_later(): void
    {
        $request = new Request(['entries' => ['harbour-view']], 'call-refused');
        $user = $this->staff('super', super: true);

        // Nothing to publish yet, so no card...
        $this->assertNull($this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request)));

        // ...and if the entry turns up before the call runs, it still can't write.
        $this->listing('harbour-view', published: false);
        $result = json_decode($this->as($user, fn () => (new PublishEntries)->handle($request)), true);

        $this->assertStringContainsString('would have been refused', $result['error']);
        $this->assertFalse(Entry::find('listings-harbour-view')->published());
    }

    public function test_a_tool_call_that_was_never_shown_for_approval_is_refused(): void
    {
        $this->listing('harbour-view', published: false);

        $result = json_decode($this->as($this->staff('super', super: true), fn () => (new PublishEntries)->handle(new Request(['entries' => ['harbour-view']], 'call-never-shown'))), true);

        $this->assertStringContainsString("There's no record of this change being shown for approval", $result['error']);
        $this->assertFalse(Entry::find('listings-harbour-view')->published());
    }

    public function test_a_csv_row_created_since_the_card_refuses_the_import(): void
    {
        $this->listing('harbour-view', ['mls' => 'A100']);
        $this->attachCsv("mls,title,price\nA100,Harbour View,525000\nA200,Garden Suite,1\n");
        $arguments = ['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price']], 'match_by' => 'mls'];
        $request = new Request($arguments, 'call-csv');
        $user = $this->lister();

        $this->as($user, fn () => (new ImportCsv)->shouldRequestApproval($request));
        $this->listing('garden-suite', ['mls' => 'A200']);

        $result = json_decode($this->as($user, fn () => (new ImportCsv)->handle($request)), true);

        $this->assertStringContainsString('This changed since you approved it', $result['error']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_set_anchors_on_the_card_say_what_they_point_at(): void
    {
        $this->listing('harbour-view', ['story' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First paragraph here.']]],
            ['type' => 'set', 'attrs' => ['id' => 'q1', 'values' => ['type' => 'quote', 'text' => 'Lovely']]],
        ]]);

        $reason = $this->as($this->lister(), fn () => (new UpdateEntry)->shouldRequestApproval(new Request(['entry' => 'harbour-view', 'sets' => [
            ['field' => 'story', 'action' => 'add', 'type' => 'quote', 'position' => 'after paragraph 1', 'values' => [['handle' => 'text', 'value' => 'New']]],
            ['field' => 'story', 'action' => 'move', 'set_id' => 'set 2', 'position' => 'start'],
        ]]))->reason);

        $this->assertStringContainsString('Add Quote set after paragraph 1 ("First paragraph here.")', $reason);
        $this->assertStringContainsString('Move Quote set (id q1) at the start', $reason);
    }

    public function test_adding_a_set_runs_after_approval(): void
    {
        $this->listing('harbour-view', ['story' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro.']]]]]);
        $request = new Request(['entry' => 'harbour-view', 'sets' => [['field' => 'story', 'action' => 'add', 'type' => 'quote', 'values' => [['handle' => 'text', 'value' => 'New']]]]], 'call-add-set');
        $user = $this->lister();

        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request));
        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($request)), true);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('New', Entry::find('listings-harbour-view')->get('story')[1]['attrs']['values']['text']);
    }

    public function test_a_card_stays_a_card_when_its_answered_after_things_changed(): void
    {
        $this->listing('harbour-view', published: false);
        $request = new Request(['entries' => ['harbour-view']], 'call-stays');
        $user = $this->staff('super', super: true);

        $this->assertNotNull($this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request)));

        // Deleted before the answer: the resume still sees a gated call,
        // and running it refuses.
        Entry::find('listings-harbour-view')->delete();

        $this->assertNotNull($this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request)));
        $result = json_decode($this->as($user, fn () => (new PublishEntries)->handle($request)), true);

        $this->assertArrayHasKey('error', $result);
    }

    public function test_publishing_an_entry_edited_since_the_card_is_refused(): void
    {
        $this->listing('harbour-view', published: false);
        $request = new Request(['entries' => ['harbour-view']], 'call-pub-drift');
        $user = $this->staff('super', super: true);

        $this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request));
        Entry::find('listings-harbour-view')->published(true)->save();

        $result = json_decode($this->as($user, fn () => (new PublishEntries)->handle($request)), true);

        $this->assertArrayHasKey('error', $result);
    }

    public function test_two_approved_changes_to_different_fields_of_one_entry_both_run(): void
    {
        $this->listing('harbour-view');
        $user = $this->lister();
        $price = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-price');
        $summary = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'summary', 'value' => 'Lovely']]], 'call-summary');

        // Both cards are shown, then both approved together.
        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($price));
        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($summary));
        $this->as($user, fn () => (new UpdateEntry)->handle($price));
        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($summary)), true);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(525000, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame('Lovely', Entry::find('listings-harbour-view')->get('summary'));
    }

    // Revisions and creates (Michael, 2026-12-09)

    private function revisionsOnListings(): void
    {
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => sys_get_temp_dir().'/statamic-converse-revisions-'.uniqid(), 'statamic-converse.revisions' => 'refuse']);
        Collection::find('listings')->revisionsEnabled(true)->save();
    }

    public function test_drafts_can_be_created_in_collections_with_revisions_even_when_edits_are_refused(): void
    {
        $this->revisionsOnListings();

        $result = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'Garden Suite', 'fields' => [['handle' => 'price', 'value' => '1']]]);

        $this->assertArrayHasKey('created', $result);
        $this->assertFalse(Entry::query()->where('collection', 'listings')->where('slug', 'garden-suite')->first()->published());
    }

    public function test_a_csv_import_into_a_collection_with_revisions_makes_drafts_but_wont_publish(): void
    {
        $this->revisionsOnListings();
        $this->attachCsv("mls,title,price\nA200,Garden Suite,1\n");
        $arguments = ['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price']], 'match_by' => 'mls'];

        $this->assertStringContainsString('uses revisions, so new entries can only be drafts', $this->tool(ImportCsv::class, [...$arguments, 'publish' => true], $this->staff('super', super: true))['error']);
        $this->assertNull(Entry::query()->where('collection', 'listings')->where('mls', 'A200')->first());

        $this->tool(ImportCsv::class, $arguments);

        $this->assertFalse(Entry::query()->where('collection', 'listings')->where('mls', 'A200')->first()->published());
    }
}
