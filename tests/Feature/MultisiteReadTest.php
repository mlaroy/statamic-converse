<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\CreateTerm;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;

/**
 * On multisite, viewing a collection isn't enough: Statamic's entry policy
 * also checks the entry's site, and search_entries follows it.
 */
class MultisiteReadTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('statamic.system.multisite', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'en' => ['name' => 'English', 'url' => '/', 'locale' => 'en_US'],
            'fr' => ['name' => 'French', 'url' => '/fr/', 'locale' => 'fr_FR'],
        ]);
        Collection::find('pages')->sites(['en', 'fr'])->save();

        Entry::make()->collection('pages')->locale('en')->id('pages-about')->slug('about')
            ->data(['title' => 'About', 'content' => 'We restore wooden boats.'])->save();
        Entry::make()->collection('pages')->locale('fr')->id('pages-secret')->slug('secret')
            ->data(['title' => 'Secret French page', 'content' => 'Boats, in French.'])->save();
    }

    private function editor()
    {
        return $this->staff('en-editor', ['access cp', 'use converse assistant', 'view pages entries', 'access en site']);
    }

    public function test_titles_and_slugs_skip_entries_on_sites_the_user_cant_access(): void
    {
        $all = $this->as($this->editor(), fn () => json_decode((new SearchEntries)->handle(new Request([])), true));
        $bySlug = $this->as($this->editor(), fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'secret'])), true));

        $this->assertSame(['About'], array_column($all['entries'], 'title'));
        $this->assertSame([], $bySlug['entries']);
    }

    public function test_index_results_skip_entries_on_sites_the_user_cant_access(): void
    {
        config(['statamic.search.indexes.converse_test' => [
            'driver' => 'local',
            'searchables' => ['collection:pages'],
            'fields' => ['title', 'content'],
        ]]);
        Search::index('converse_test')->update();
        config(['statamic-converse.search_index' => 'converse_test']);

        $result = $this->as($this->editor(), fn () => json_decode((new SearchEntries)->handle(new Request(['query' => 'boats'])), true));

        $this->assertSame('search index: converse_test', $result['searched_with']);
        $this->assertSame(['About'], array_column($result['entries'], 'title'));
    }

    public function test_a_user_with_both_sites_sees_both(): void
    {
        $user = $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'access en site', 'access fr site']);

        $result = $this->as($user, fn () => json_decode((new SearchEntries)->handle(new Request([])), true));

        $this->assertEqualsCanonicalizing(['About', 'Secret French page'], array_column($result['entries'], 'title'));
    }

    public function test_approval_lines_name_the_collection_and_site(): void
    {
        $user = $this->staff('super', super: true);

        // Published already, so the card to look at is unpublishing it.
        $reason = $this->as($user, fn () => (new UnpublishEntries)->shouldRequestApproval(new Request(['entries' => ['secret']]))->reason);

        $this->assertStringContainsString('Secret French page [pages, fr]', $reason);
    }

    public function test_the_same_slug_on_two_sites_is_ambiguous(): void
    {
        Entry::make()->collection('pages')->locale('fr')->id('pages-about-fr')->slug('about')
            ->data(['title' => 'À propos'])->save();
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about']])), true));

        $this->assertStringContainsString('About [pages, en] id pages-about', $result['error']);
        $this->assertStringContainsString('À propos [pages, fr] id pages-about-fr', $result['error']);
    }

    public function test_creating_a_term_checks_the_site_on_multisite(): void
    {
        config(['statamic.editions.addons.mlaroy/statamic-converse' => 'pro']);
        Taxonomy::make('topics')->title('Topics')->sites(['en'])->save();
        $frOnly = $this->staff('fr-editor', ['access cp', 'use converse assistant', 'view topics terms', 'create topics terms', 'access fr site']);
        $enToo = $this->staff('en-editor', ['access cp', 'use converse assistant', 'view topics terms', 'create topics terms', 'access en site']);
        $create = fn ($user) => json_decode($this->as($user, fn () => (new CreateTerm)->handle(new Request(['taxonomy' => 'topics', 'title' => 'Boats']))), true);

        $this->assertArrayHasKey('error', $create($frOnly));
        $this->assertNull(Term::find('topics::boats'));
        $this->assertArrayNotHasKey('error', $create($enToo));
    }
}
