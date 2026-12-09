<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\PreviewCsvImport;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\TagEntries;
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

    public function test_the_publish_card_marks_entries_the_person_cant_publish(): void
    {
        $this->listing('harbour-view', published: false);

        $reason = $this->as($this->lister(), fn () => (new PublishEntries)->shouldRequestApproval(new Request(['entries' => ['harbour-view']]))->reason);

        $this->assertStringContainsString("Harbour View [listings] (will be refused: lister doesn't have permission to publish", $reason);
    }
}
