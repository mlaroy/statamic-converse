<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Pro: on a multisite, writes happen on one site: a CSV import only
 * matches that site's entries, and new entries are made there.
 */
class MultisiteWritesTest extends TestCase
{
    use CallsTools;
    use HasListings;

    protected ?string $edition = 'pro';

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('statamic.system.multisite', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'default' => ['name' => 'English', 'url' => '/', 'locale' => 'en_US'],
            'fr' => ['name' => 'French', 'url' => '/fr/', 'locale' => 'fr_FR'],
        ]);
        $this->setUpListings();
        Collection::find('listings')->sites(['default', 'fr'])->save();
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    public function test_an_import_into_another_site_only_matches_and_creates_there(): void
    {
        $this->listing('harbour-view', ['mls' => 'A100']);
        Entry::make()->collection('listings')->locale('fr')->id('listings-vue-du-port')->slug('vue-du-port')->data(['title' => 'Vue du port', 'mls' => 'A100', 'price' => 100000])->save();
        $this->attachFile('listings.csv', "mls,title,price\nA100,Vue du port,5\nA300,Loft en ville,6\n", id: 'csv-1');
        $user = $this->lister('importer', ['access fr site', 'access default site']);

        $result = $this->tool(ImportCsv::class, ['attachment_id' => 'csv-1', 'collection' => 'listings', 'site' => 'fr', 'match_by' => 'mls', 'mapping' => [
            ['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price'],
        ]], $user);

        $this->assertCount(1, $result['updated'], json_encode($result));
        $this->assertCount(1, $result['created']);
        $this->assertSame(5, Entry::find('listings-vue-du-port')->get('price'));
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame('fr', Entry::query()->where('collection', 'listings')->where('title', 'Loft en ville')->first()->locale());
    }

    public function test_a_site_the_collection_isnt_on_is_refused(): void
    {
        Collection::find('listings')->sites(['default'])->save();
        $this->attachFile('listings.csv', "mls,price\nA100,5\n", id: 'csv-1');

        $result = $this->tool(ImportCsv::class, ['attachment_id' => 'csv-1', 'collection' => 'listings', 'site' => 'fr', 'match_by' => 'mls', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'price', 'field' => 'price']]], $this->lister('importer', ['access fr site', 'access default site']));

        $this->assertStringContainsString("Listings isn't used on the site [fr]", $result['error']);
    }

    public function test_create_entry_makes_the_draft_on_the_site_asked_for(): void
    {
        $this->listing('harbour-view');
        $both = $this->lister('both', ['access fr site', 'access default site']);
        $englishOnly = $this->lister('english', ['access default site']);
        $arguments = ['collection' => 'listings', 'site' => 'fr', 'title' => 'Harbour View', 'fields' => [['handle' => 'price', 'value' => '1']]];

        // The same slug is free on another site.
        $this->assertStringStartsWith('Create a draft entry "Harbour View" in Listings (fr)', $this->reason(CreateEntry::class, $arguments, $both));
        $created = Entry::find($this->tool(CreateEntry::class, $arguments, $both)['created']['id']);
        $refused = $this->tool(CreateEntry::class, [...$arguments, 'title' => 'Garden Suite'], $englishOnly);

        $this->assertSame('fr', $created->locale());
        $this->assertSame('harbour-view', $created->slug());
        $this->assertFalse($created->published());
        $this->assertStringContainsString("doesn't have permission to create Listings entries on fr", $refused['error']);
        $this->assertSame(2, Entry::query()->where('collection', 'listings')->count());
    }
}
