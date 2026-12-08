<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Search\IncludeDrafts;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;

/**
 * Reads only cover collections the user can view in the CP.
 */
class ReadToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->entry('pages', 'about');
        $this->entry('pages', 'about-the-team', published: false);
        $this->entry('articles', 'about-our-pricing');
    }

    public function test_search_only_covers_collections_the_user_can_view(): void
    {
        $user = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries']);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'about'])), true));

        $this->assertSame(['pages'], $result['collections_searched']);
        $this->assertEqualsCanonicalizing(['About', 'About The Team'], array_column($result['entries'], 'title'));
    }

    public function test_search_refuses_a_collection_the_user_cant_view(): void
    {
        $user = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries']);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['collection' => 'articles'])), true));

        $this->assertStringContainsString('no collection [articles]', $result['error']);
    }

    public function test_search_filters_by_status(): void
    {
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'about', 'status' => 'draft'])), true));

        $this->assertSame(['About The Team'], array_column($result['entries'], 'title'));
    }

    public function test_get_entry_returns_an_entry_the_user_can_view(): void
    {
        $user = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries']);

        $result = $this->as($user, fn () => json_decode((new GetEntry)->handle(new Request(['entry' => 'about'])), true));

        $this->assertSame('pages-about', $result['id']);
        $this->assertSame('published', $result['status']);
    }

    public function test_get_entry_wont_reveal_an_entry_in_a_collection_the_user_cant_view(): void
    {
        $user = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries']);

        $bySlug = $this->as($user, fn () => json_decode((new GetEntry)->handle(new Request(['entry' => 'about-our-pricing'])), true));
        $byId = $this->as($user, fn () => json_decode((new GetEntry)->handle(new Request(['entry' => 'articles-about-our-pricing'])), true));

        $this->assertArrayHasKey('error', $bySlug);
        $this->assertArrayHasKey('error', $byId);
    }

    public function test_reads_need_the_assistant_permission_and_a_known_user(): void
    {
        $user = $this->staff('viewer', ['access cp', 'view pages entries']);

        $noPermission = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request([])), true));
        $noThread = json_decode((new SearchEntries)->handle(new Request([])), true);

        $this->assertStringContainsString('use converse assistant', $noPermission['error']);
        $this->assertArrayHasKey('error', $noThread);
    }

    private function withSearchIndex(): void
    {
        config(['statamic.search.indexes.converse_test' => [
            'driver' => 'local',
            'searchables' => ['collection:pages', 'collection:articles'],
            'fields' => ['title', 'content'],
        ]]);
        Entry::find('pages-about')->set('content', 'We restore wooden boats.')->save();
        Entry::find('articles-about-our-pricing')->set('content', 'Boats are priced by length.')->save();
        Search::index('converse_test')->update();
        config(['statamic-converse.search_index' => 'converse_test']);
    }

    public function test_search_uses_the_configured_index_for_content(): void
    {
        $this->withSearchIndex();
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'boats'])), true));

        $this->assertEqualsCanonicalizing(['About', 'About Our Pricing'], array_column($result['entries'], 'title'));
        $this->assertSame('search index: converse_test', $result['searched_with']);
    }

    public function test_index_results_still_respect_viewable_collections(): void
    {
        $this->withSearchIndex();
        $user = $this->staff('pages-editor', ['access cp', 'use converse assistant', 'view pages entries']);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'boats'])), true));

        $this->assertSame(['About'], array_column($result['entries'], 'title'));
    }

    public function test_without_an_index_it_matches_titles_and_slugs_only(): void
    {
        config(['statamic-converse.search_index' => null]);
        Entry::find('pages-about')->set('content', 'We restore wooden boats.')->save();
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'boats'])), true));

        $this->assertSame([], $result['entries']);
        $this->assertSame('titles and slugs', $result['searched_with']);
    }

    public function test_an_unknown_index_falls_back_to_titles(): void
    {
        config(['statamic-converse.search_index' => 'does_not_exist']);
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'about'])), true));

        $this->assertSame('titles and slugs', $result['searched_with']);
        $this->assertNotEmpty($result['entries']);
    }

    public function test_the_include_drafts_filter_lets_editors_find_drafts(): void
    {
        config(['statamic.search.indexes.converse_drafts' => [
            'driver' => 'local',
            'searchables' => ['collection:pages'],
            'fields' => ['title', 'content'],
            'filter' => IncludeDrafts::class,
        ]]);
        Entry::find('pages-about-the-team')->set('content', 'Meet the crew who restore the boats.')->save();
        Search::index('converse_drafts')->update();
        config(['statamic-converse.search_index' => 'converse_drafts']);
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'crew', 'status' => 'draft'])), true));

        $this->assertSame(['About The Team'], array_column($result['entries'], 'title'));
    }

    public function test_get_entry_asks_for_the_id_when_a_title_matches_several_entries(): void
    {
        $this->entry('articles', 'about');
        $user = $this->staff('super', super: true);

        $ambiguous = $this->as($user, fn () => json_decode((new GetEntry)->handle(new Request(['entry' => 'about'])), true));
        $withCollection = $this->as($user, fn () => json_decode((new GetEntry)->handle(new Request(['entry' => 'about', 'collection' => 'articles'])), true));

        $this->assertStringContainsString('matches 2 entries', $ambiguous['error']);
        $this->assertSame('articles-about', $withCollection['id']);
    }
}
