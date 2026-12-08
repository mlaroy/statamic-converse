<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Laravel\Ai\Tools\Request;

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
}
