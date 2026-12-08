<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Statamic\Facades\Site;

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
}
