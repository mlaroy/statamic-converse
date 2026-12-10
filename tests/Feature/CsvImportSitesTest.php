<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Pro: on a multisite, a CSV import works on one site: it only matches
 * that site's entries and creates new ones there.
 */
class CsvImportSitesTest extends TestCase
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
}
